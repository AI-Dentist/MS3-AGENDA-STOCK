<?php

namespace Tests\Unit;

use App\Infrastructure\Persistence\DynamoDB\DynamoDbConnectionManager;
use Illuminate\Support\Env;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DynamoDbConnectionManagerTest extends TestCase
{
    protected function tearDown(): void
    {
        DynamoDbConnectionManager::reset();
        Env::getRepository()->clear('DYNAMODB_ENDPOINT');
        Env::getRepository()->clear('DYNAMODB_FALLBACK_MEMORY');
        Env::getRepository()->clear('DYNAMODB_TEST_LIVE');
        putenv('DYNAMODB_ENDPOINT');
        putenv('DYNAMODB_FALLBACK_MEMORY');
        putenv('DYNAMODB_TEST_LIVE');
        unset($_ENV['DYNAMODB_ENDPOINT'], $_ENV['DYNAMODB_FALLBACK_MEMORY'], $_ENV['DYNAMODB_TEST_LIVE']);
        parent::tearDown();
    }

    public function test_selects_cloud_connectivity_as_available_when_endpoint_env_is_absent(): void
    {
        DynamoDbConnectionManager::reset();
        Env::getRepository()->set('DYNAMODB_TEST_LIVE', 'true');
        Env::getRepository()->clear('DYNAMODB_ENDPOINT');
        putenv('DYNAMODB_TEST_LIVE=true');
        $_ENV['DYNAMODB_TEST_LIVE'] = 'true';
        putenv('DYNAMODB_ENDPOINT');
        unset($_ENV['DYNAMODB_ENDPOINT'], $_SERVER['DYNAMODB_ENDPOINT']);

        $this->assertTrue(
            DynamoDbConnectionManager::isAvailable(),
            'DynamoDbConnectionManager should select AWS cloud connectivity as available when DYNAMODB_ENDPOINT is absent'
        );
    }

    #[TestWith([''])]
    #[TestWith(['false'])]
    public function test_explicitly_disabled_endpoint_keeps_sdk_off_with_memory_fallback(string $endpoint): void
    {
        DynamoDbConnectionManager::reset();
        Env::getRepository()->set('DYNAMODB_TEST_LIVE', 'true');
        Env::getRepository()->set('DYNAMODB_ENDPOINT', $endpoint);
        Env::getRepository()->set('DYNAMODB_FALLBACK_MEMORY', 'true');

        $this->assertTrue(DynamoDbConnectionManager::canUseInMemoryFallback());
        $this->assertFalse(DynamoDbConnectionManager::isAvailable());
    }

    public function test_probes_custom_endpoint_when_dynamodb_endpoint_is_explicitly_configured(): void
    {
        DynamoDbConnectionManager::reset();
        Env::getRepository()->set('DYNAMODB_TEST_LIVE', 'true');
        Env::getRepository()->set('DYNAMODB_ENDPOINT', 'http://127.0.0.1:9');
        putenv('DYNAMODB_TEST_LIVE=true');
        $_ENV['DYNAMODB_TEST_LIVE'] = 'true';
        putenv('DYNAMODB_ENDPOINT=http://127.0.0.1:9');
        $_ENV['DYNAMODB_ENDPOINT'] = 'http://127.0.0.1:9';

        $this->assertFalse(
            DynamoDbConnectionManager::isAvailable(),
            'DynamoDbConnectionManager should probe custom endpoint and report unavailable when port is closed'
        );
    }

    public function test_can_use_in_memory_fallback_in_testing_environment_by_default(): void
    {
        DynamoDbConnectionManager::reset();
        Env::getRepository()->clear('DYNAMODB_FALLBACK_MEMORY');
        putenv('DYNAMODB_FALLBACK_MEMORY');
        unset($_ENV['DYNAMODB_FALLBACK_MEMORY']);

        $this->assertTrue(
            DynamoDbConnectionManager::canUseInMemoryFallback(),
            'In testing environment without explicit setting, in-memory fallback should be allowed'
        );
    }

    public function test_can_use_in_memory_fallback_respects_explicit_false(): void
    {
        DynamoDbConnectionManager::reset();
        Env::getRepository()->set('DYNAMODB_FALLBACK_MEMORY', 'false');
        putenv('DYNAMODB_FALLBACK_MEMORY=false');
        $_ENV['DYNAMODB_FALLBACK_MEMORY'] = 'false';

        $this->assertFalse(
            DynamoDbConnectionManager::canUseInMemoryFallback(),
            'When DYNAMODB_FALLBACK_MEMORY=false, in-memory fallback must be disabled'
        );
    }

    public function test_can_use_in_memory_fallback_respects_explicit_true(): void
    {
        DynamoDbConnectionManager::reset();
        Env::getRepository()->set('DYNAMODB_FALLBACK_MEMORY', 'true');
        putenv('DYNAMODB_FALLBACK_MEMORY=true');
        $_ENV['DYNAMODB_FALLBACK_MEMORY'] = 'true';

        $this->assertTrue(
            DynamoDbConnectionManager::canUseInMemoryFallback(),
            'When DYNAMODB_FALLBACK_MEMORY=true, in-memory fallback must be allowed'
        );
    }
}
