<?php

namespace Tests\Feature;

use App\Application\UseCases\RegistrarMovimientoStockUseCase;
use App\Domain\Entities\Insumo;
use App\Domain\Exceptions\StockMovementException;
use App\Infrastructure\Persistence\DynamoDB\DynamoDbConnectionManager;
use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDb\Marshaler;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Env;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

class DynamoDbEndpointOptOutTest extends TestCase
{
    private ?string $previousEndpoint;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEndpoint = Env::getRepository()->get('DYNAMODB_ENDPOINT');
        // An availability override must not bypass an explicit opt-out.
        DynamoDbConnectionManager::setAvailable(true);
    }

    protected function tearDown(): void
    {
        $this->setEndpoint($this->previousEndpoint);
        DynamoDbConnectionManager::reset();
        parent::tearDown();
    }

    #[TestWith(['', null])]
    #[TestWith(['false', 'probe-key'])]
    public function test_disabled_endpoint_blocks_stock_reads(string $endpoint, ?string $key): void
    {
        $this->setEndpoint($endpoint);
        $calls = [];
        $sdk = Mockery::mock(DynamoDbClient::class);
        $sdk->shouldReceive('getItem')->andReturnUsing(function () use (&$calls): never {
            $calls[] = 'getItem';
            throw new RuntimeException('Synthetic SDK tripwire');
        });
        $sdk->shouldNotReceive('transactWriteItems');
        $this->app->instance(DynamoDbClient::class, $sdk);

        $this->assertStockUnavailable($key);
        self::assertSame([], $calls);
    }

    #[TestWith([''])]
    #[TestWith(['false'])]
    public function test_disabling_endpoint_after_stock_read_blocks_commit(string $endpoint): void
    {
        $this->setEndpoint(null);
        $calls = [];
        $sdk = Mockery::mock(DynamoDbClient::class);
        $sdk->shouldReceive('getItem')->once()->andReturnUsing(function () use ($endpoint): array {
            $this->setEndpoint($endpoint);

            return $this->stockItem();
        });
        $sdk->shouldReceive('transactWriteItems')->andReturnUsing(function () use (&$calls): never {
            $calls[] = 'transactWriteItems';
            throw new RuntimeException('Synthetic SDK tripwire');
        });
        $this->app->instance(DynamoDbClient::class, $sdk);

        $this->assertStockUnavailable();
        self::assertSame([], $calls);
    }

    #[TestWith([''])]
    #[TestWith(['false'])]
    public function test_disabled_endpoint_blocks_setup_and_seeding(string $endpoint): void
    {
        $this->setEndpoint($endpoint);
        $calls = [];
        $sdk = Mockery::mock(DynamoDbClient::class);
        $sdk->shouldReceive('listTables')->andReturnUsing(function () use (&$calls): never {
            $calls[] = 'listTables';
            throw new RuntimeException('Synthetic SDK tripwire');
        });
        $sdk->shouldNotReceive('createTable');
        $sdk->shouldNotReceive('putItem');
        $this->app->instance(DynamoDbClient::class, $sdk);

        $command = new CommandTester($this->app->make(Kernel::class)->all()['dynamodb:setup']);
        $status = $command->execute(['--seed' => true], ['capture_stderr_separately' => true, 'decorated' => false]);

        self::assertSame([], $calls);
        self::assertSame(1, $status);
        self::assertSame("DynamoDB está deshabilitado: DYNAMODB_ENDPOINT está vacío o es false.\n", $command->getDisplay(true));
        self::assertSame('', $command->getErrorOutput(true));
    }

    #[TestWith([null])]
    #[TestWith(['http://127.0.0.1:9'])]
    public function test_enabled_endpoint_preserves_stock_dispatch_to_injected_sdk(?string $endpoint): void
    {
        $this->setEndpoint($endpoint);
        DynamoDbConnectionManager::setAvailable(false);
        $sdk = Mockery::mock(DynamoDbClient::class);
        $sdk->shouldReceive('getItem')->once()->andReturn($this->stockItem());
        $sdk->shouldReceive('transactWriteItems')->once()->andReturn([]);
        $this->app->instance(DynamoDbClient::class, $sdk);

        $outcome = $this->registerStock();

        self::assertSame(201, $outcome['status']);
        self::assertSame(11, $outcome['body']['data']['insumo']['stock_actual']);
    }

    private function assertStockUnavailable(?string $key = null): void
    {
        try {
            $this->registerStock($key);
            self::fail('Stock registration should report unavailable.');
        } catch (StockMovementException $e) {
            self::assertSame(503, $e->status);
            self::assertSame('STOCK_WRITE_UNAVAILABLE', $e->errorCode);
            self::assertSame('No se pudo confirmar el movimiento de stock. Consulte el resultado antes de reintentar.', $e->getMessage());
        }
    }

    private function registerStock(?string $key = null): array
    {
        return $this->app->make(RegistrarMovimientoStockUseCase::class)->execute([
            'insumo_id' => 'probe', 'tipo_movimiento' => 'AJUSTE', 'cantidad' => 1, 'motivo' => 'Probe',
        ], $key, 'probe-actor');
    }

    private function stockItem(): array
    {
        $insumo = new Insumo('probe', 'SYN', 'Synthetic', 10, 2, 'Unidad');

        return ['Item' => (new Marshaler)->marshalItem($insumo->toArray())];
    }

    private function setEndpoint(?string $endpoint): void
    {
        $env = Env::getRepository();
        $endpoint === null ? $env->clear('DYNAMODB_ENDPOINT') : $env->set('DYNAMODB_ENDPOINT', $endpoint);
    }
}
