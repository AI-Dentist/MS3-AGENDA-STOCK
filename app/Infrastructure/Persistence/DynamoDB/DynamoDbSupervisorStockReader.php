<?php

namespace App\Infrastructure\Persistence\DynamoDB;

use Aws\DynamoDb\DynamoDbClient;
use RuntimeException;

class DynamoDbSupervisorStockReader
{
    public function countShortages(): int
    {
        if (DynamoDbConnectionManager::isEndpointDisabled() || ! DynamoDbConnectionManager::isAvailable()) {
            throw new RuntimeException('DynamoDB stock evidence is unavailable.');
        }

        // This aggregate cannot use the inventory repository's seeded fallback or single-page read.
        $client = app(DynamoDbClient::class);
        $args = [
            'TableName' => 'insumos',
            'ConsistentRead' => true,
            'ProjectionExpression' => 'stock_actual, stock_minimo',
        ];
        $shortages = 0;
        $seenCursors = [];

        while (true) {
            $page = $client->scan($args)->toArray();
            $items = $page['Items'] ?? null;
            if (! is_array($items) || ! array_is_list($items)) {
                throw new RuntimeException('Invalid stock page items.');
            }
            foreach (['Count', 'ScannedCount'] as $field) {
                if (array_key_exists($field, $page) && $page[$field] !== count($items)) {
                    throw new RuntimeException('Incomplete stock page.');
                }
            }

            foreach ($items as $item) {
                // Match Insumo::requiereReposicion(), including equality.
                if ($this->stockInteger($item['stock_actual'] ?? null) <= $this->stockInteger($item['stock_minimo'] ?? null)) {
                    $shortages++;
                }
            }

            if (! array_key_exists('LastEvaluatedKey', $page) || $page['LastEvaluatedKey'] === []) {
                return $shortages;
            }
            $cursor = $page['LastEvaluatedKey'];
            $id = $cursor['id']['S'] ?? null;
            if (! is_string($id) || $id === '' || $cursor !== ['id' => ['S' => $id]] || isset($seenCursors[$id])) {
                throw new RuntimeException('Invalid stock pagination cursor.');
            }
            $seenCursors[$id] = true;
            $args['ExclusiveStartKey'] = $cursor;
        }
    }

    private function stockInteger(mixed $attribute): int
    {
        $number = $attribute['N'] ?? null;
        $value = is_string($number) ? filter_var($number, FILTER_VALIDATE_INT) : false;
        if ($value === false || (string) $value !== $number || $attribute !== ['N' => $number]) {
            throw new RuntimeException('Invalid stock quantity.');
        }

        return $value;
    }
}
