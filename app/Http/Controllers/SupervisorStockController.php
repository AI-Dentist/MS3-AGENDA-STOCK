<?php

namespace App\Http\Controllers;

use App\Infrastructure\Persistence\DynamoDB\DynamoDbSupervisorStockReader;
use Illuminate\Http\JsonResponse;
use Throwable;

class SupervisorStockController extends Controller
{
    public function __invoke(DynamoDbSupervisorStockReader $stock): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store'];
        try {
            return response()->json(['shortageCount' => $stock->countShortages()], 200, $headers);
        } catch (Throwable) {
            return response()->json(['error' => 'Stock evidence unavailable.'], 503, $headers);
        }
    }
}
