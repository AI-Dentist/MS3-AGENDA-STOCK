<?php

namespace App\Infrastructure\Persistence\DynamoDB;

use Illuminate\Support\Env;

class DynamoDbConnectionManager
{
    private static ?bool $isAvailable = null;

    /**
     * Determine whether the local/remote DynamoDB endpoint is currently reachable.
     * Caches the result to prevent high latency on subsequent calls.
     */
    public static function isAvailable(): bool
    {
        if (self::$isAvailable !== null) {
            return self::$isAvailable;
        }

        // In automated testing environment, default to in-memory store for instant execution
        // unless explicitly testing against a live DynamoDB instance.
        $isTesting = env('APP_ENV') === 'testing'
            || (function_exists('app') && method_exists(app(), 'environment') && app()->environment('testing'));

        $liveTesting = filter_var(env('DYNAMODB_TEST_LIVE', false), FILTER_VALIDATE_BOOLEAN);

        if ($isTesting && ! $liveTesting) {
            self::$isAvailable = false;

            return false;
        }

        $endpoint = env('DYNAMODB_ENDPOINT');
        if (! empty($endpoint)) {
            $parts = parse_url($endpoint);
            $host = $parts['host'] ?? '127.0.0.1';
            $port = $parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80);

            $fp = @fsockopen($host, (int) $port, $errno, $errstr, 0.05);
            if ($fp) {
                fclose($fp);
                self::$isAvailable = true;
            } else {
                self::$isAvailable = false;
            }

            return self::$isAvailable;
        }

        self::$isAvailable = ! self::isEndpointDisabled();

        return self::$isAvailable;
    }

    /**
     * An absent endpoint selects AWS; a present, empty or false endpoint opts out.
     * This configuration check does not probe connectivity or consult its cache.
     */
    public static function isEndpointDisabled(): bool
    {
        return Env::getRepository()->has('DYNAMODB_ENDPOINT') && empty(env('DYNAMODB_ENDPOINT'));
    }

    /**
     * Determine whether fallback to in-memory store is permitted.
     * In production, silent memory substitution is strictly forbidden.
     * Fallback is only allowed in testing environments or when explicitly configured via DYNAMODB_FALLBACK_MEMORY=true.
     */
    public static function canUseInMemoryFallback(): bool
    {
        $explicitFallback = env('DYNAMODB_FALLBACK_MEMORY');
        if ($explicitFallback !== null && $explicitFallback !== '') {
            return filter_var($explicitFallback, FILTER_VALIDATE_BOOLEAN);
        }

        $isTesting = env('APP_ENV') === 'testing'
            || (function_exists('app') && method_exists(app(), 'environment') && app()->environment('testing'));

        return (bool) $isTesting;
    }

    public static function setAvailable(?bool $available): void
    {
        self::$isAvailable = $available;
    }

    public static function reset(): void
    {
        self::$isAvailable = null;
    }
}
