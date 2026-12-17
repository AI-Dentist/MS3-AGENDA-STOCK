<?php

namespace Tests\Feature;

use App\Domain\Entities\Cita;
use App\Domain\Entities\Horario;
use App\Domain\Entities\Insumo;
use App\Domain\Entities\MovimientoStock;
use App\Domain\Repositories\CitaRepositoryInterface;
use App\Domain\Repositories\HorarioRepositoryInterface;
use App\Domain\Repositories\InsumoRepositoryInterface;
use App\Domain\Repositories\MovimientoStockRepositoryInterface;
use App\Infrastructure\Persistence\DynamoDB\DynamoDbConnectionManager;
use Aws\CommandInterface;
use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDb\Exception\DynamoDbException;
use Illuminate\Support\Env;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class DynamoDbRepositoryFailClosedTest extends TestCase
{
    protected function tearDown(): void
    {
        DynamoDbConnectionManager::reset();
        Env::getRepository()->clear('DYNAMODB_FALLBACK_MEMORY');
        putenv('DYNAMODB_FALLBACK_MEMORY');
        unset($_ENV['DYNAMODB_FALLBACK_MEMORY']);
        parent::tearDown();
    }

    public function test_insumo_repository_fails_closed_when_unavailable_and_fallback_disabled(): void
    {
        DynamoDbConnectionManager::setAvailable(false);
        Env::getRepository()->set('DYNAMODB_FALLBACK_MEMORY', 'false');
        putenv('DYNAMODB_FALLBACK_MEMORY=false');
        $_ENV['DYNAMODB_FALLBACK_MEMORY'] = 'false';

        $repo = $this->app->make(InsumoRepositoryInterface::class);

        $this->expectException(RuntimeException::class);
        $repo->findAll();
    }

    public function test_insumo_repository_find_by_id_fails_closed_when_unavailable_and_fallback_disabled(): void
    {
        DynamoDbConnectionManager::setAvailable(false);
        Env::getRepository()->set('DYNAMODB_FALLBACK_MEMORY', 'false');
        putenv('DYNAMODB_FALLBACK_MEMORY=false');
        $_ENV['DYNAMODB_FALLBACK_MEMORY'] = 'false';

        $repo = $this->app->make(InsumoRepositoryInterface::class);

        $this->expectException(RuntimeException::class);
        $repo->findById('ins-001');
    }

    public function test_insumo_repository_save_fails_closed_when_unavailable_and_fallback_disabled(): void
    {
        DynamoDbConnectionManager::setAvailable(false);
        Env::getRepository()->set('DYNAMODB_FALLBACK_MEMORY', 'false');
        putenv('DYNAMODB_FALLBACK_MEMORY=false');
        $_ENV['DYNAMODB_FALLBACK_MEMORY'] = 'false';

        $repo = $this->app->make(InsumoRepositoryInterface::class);
        $insumo = new Insumo('ins-999', 'TEST-CODE', 'Test Insumo', 10, 5, 'Unidades');

        $this->expectException(RuntimeException::class);
        $repo->save($insumo);
    }

    public function test_cita_repository_fails_closed_when_unavailable_and_fallback_disabled(): void
    {
        DynamoDbConnectionManager::setAvailable(false);
        Env::getRepository()->set('DYNAMODB_FALLBACK_MEMORY', 'false');
        putenv('DYNAMODB_FALLBACK_MEMORY=false');
        $_ENV['DYNAMODB_FALLBACK_MEMORY'] = 'false';

        $repo = $this->app->make(CitaRepositoryInterface::class);

        $this->expectException(RuntimeException::class);
        $repo->findAll();
    }

    public function test_movimiento_stock_repository_fails_closed_when_unavailable_and_fallback_disabled(): void
    {
        DynamoDbConnectionManager::setAvailable(false);
        Env::getRepository()->set('DYNAMODB_FALLBACK_MEMORY', 'false');
        putenv('DYNAMODB_FALLBACK_MEMORY=false');
        $_ENV['DYNAMODB_FALLBACK_MEMORY'] = 'false';

        $repo = $this->app->make(MovimientoStockRepositoryInterface::class);

        $this->expectException(RuntimeException::class);
        $repo->findAll();
    }

    public function test_horario_repository_fails_closed_when_unavailable_and_fallback_disabled(): void
    {
        DynamoDbConnectionManager::setAvailable(false);
        Env::getRepository()->set('DYNAMODB_FALLBACK_MEMORY', 'false');
        putenv('DYNAMODB_FALLBACK_MEMORY=false');
        $_ENV['DYNAMODB_FALLBACK_MEMORY'] = 'false';

        $repo = $this->app->make(HorarioRepositoryInterface::class);

        $this->expectException(RuntimeException::class);
        $repo->findAll();
    }

    public function test_repositories_allow_in_memory_fallback_when_explicitly_configured(): void
    {
        DynamoDbConnectionManager::setAvailable(false);
        Env::getRepository()->set('DYNAMODB_FALLBACK_MEMORY', 'true');
        putenv('DYNAMODB_FALLBACK_MEMORY=true');
        $_ENV['DYNAMODB_FALLBACK_MEMORY'] = 'true';

        $insumoRepo = $this->app->make(InsumoRepositoryInterface::class);
        $citaRepo = $this->app->make(CitaRepositoryInterface::class);

        $insumos = $insumoRepo->findAll();
        $this->assertIsArray($insumos);
        $this->assertNotEmpty($insumos);

        $citas = $citaRepo->findAll();
        $this->assertIsArray($citas);
    }

    public function test_repository_rethrows_aws_exception_when_fallback_is_disabled(): void
    {
        DynamoDbConnectionManager::setAvailable(true);
        Env::getRepository()->set('DYNAMODB_FALLBACK_MEMORY', 'false');
        putenv('DYNAMODB_FALLBACK_MEMORY=false');
        $_ENV['DYNAMODB_FALLBACK_MEMORY'] = 'false';

        $mockClient = Mockery::mock(DynamoDbClient::class);
        $mockCommand = Mockery::mock(CommandInterface::class);
        $awsException = new DynamoDbException('DynamoDB service unavailable', $mockCommand, [
            'code' => 'ProvisionedThroughputExceededException',
        ]);

        $mockClient->shouldReceive('scan')
            ->once()
            ->andThrow($awsException);

        $this->app->instance(DynamoDbClient::class, $mockClient);

        $repo = $this->app->make(InsumoRepositoryInterface::class);

        $this->expectException(DynamoDbException::class);
        $repo->findAll();
    }
}
