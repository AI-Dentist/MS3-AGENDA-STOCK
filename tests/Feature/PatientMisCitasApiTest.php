<?php

namespace Tests\Feature;

use App\Domain\Entities\Cita;
use App\Domain\Repositories\CitaRepositoryInterface;
use App\Domain\Services\MlInferenceServiceInterface;
use App\Http\Middleware\KeycloakAuthMiddleware;
use App\Infrastructure\Persistence\DynamoDB\DynamoDbCitaRepository;
use App\Infrastructure\Persistence\DynamoDB\DynamoDbConnectionManager;
use Aws\Command;
use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDb\Exception\DynamoDbException;
use Aws\DynamoDb\Marshaler;
use Aws\Result;
use Firebase\JWT\JWT;
use Illuminate\Support\Env;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PatientMisCitasApiTest extends TestCase
{
    private const ENDPOINT = '/api/agendamiento/mis-citas';

    private const PATIENT = 'patient-verified';

    private DynamoDbClient $dynamo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dynamo = Mockery::mock(DynamoDbClient::class);
        $this->app->instance(DynamoDbClient::class, $this->dynamo);
        DynamoDbConnectionManager::setAvailable(true);
        DynamoDbCitaRepository::resetInMemoryStore();
        $this->beforeApplicationDestroyed(function () {
            DynamoDbCitaRepository::resetInMemoryStore();
            DynamoDbConnectionManager::reset();
        });
    }

    public function test_missing_token_is_rejected_before_reading_appointments(): void
    {
        Env::getRepository()->set('ENFORCE_KEYCLOAK_IN_TESTS', 'true');
        $ml = Mockery::spy(MlInferenceServiceInterface::class);
        $this->app->instance(MlInferenceServiceInterface::class, $ml);
        $this->dynamo->shouldNotReceive('scan');

        try {
            $this->getJson(self::ENDPOINT)
                ->assertUnauthorized()
                ->assertJsonPath('success', false)
                ->assertJsonPath('code', 'UNAUTHORIZED')
                ->assertJsonMissingPath('data')
                ->assertJsonMissingPath('citas');
        } finally {
            Env::getRepository()->clear('ENFORCE_KEYCLOAK_IN_TESTS');
        }

        $ml->shouldNotHaveReceived('checkHealth');
        $ml->shouldNotHaveReceived('predictNoShowBatch');
    }

    public static function rejectedIdentities(): array
    {
        return [
            'admin' => ['ADMIN', self::PATIENT, 'FORBIDDEN_ROLE', 403],
            'dentist' => ['ODONTOLOGO', self::PATIENT, 'FORBIDDEN_ROLE', 403],
            'receptionist' => ['RECEPCIONISTA', self::PATIENT, 'FORBIDDEN_ROLE', 403],
            'assistant' => ['ASISTENTE', self::PATIENT, 'FORBIDDEN_ROLE', 403],
            'missing claim' => ['PACIENTE', null, 'FORBIDDEN_CLAIM', 403],
            'empty claim' => ['PACIENTE', '', 'FORBIDDEN_CLAIM', 403],
            'blank claim' => ['PACIENTE', '   ', 'FORBIDDEN_CLAIM', 403],
            'non-string claim' => ['PACIENTE', 123, 'FORBIDDEN_CLAIM', 403],
            'unverified token' => ['PACIENTE', self::PATIENT, 'INVALID_TOKEN', 401],
        ];
    }

    #[DataProvider('rejectedIdentities')]
    public function test_mis_citas_requires_a_verified_patient_identity(string $role, mixed $claim, string $code, int $status): void
    {
        $ml = Mockery::spy(MlInferenceServiceInterface::class);
        $this->app->instance(MlInferenceServiceInterface::class, $ml);
        $this->dynamo->shouldNotReceive('scan');
        $token = $code === 'INVALID_TOKEN' ? 'invalid-token' : $this->token($role, $claim);

        $this->withToken($token)
            ->getJson(self::ENDPOINT.'?paciente_id='.self::PATIENT)
            ->assertStatus($status)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', $code)
            ->assertJsonMissingPath('data')
            ->assertJsonMissingPath('citas');

        $ml->shouldNotHaveReceived('checkHealth');
        $ml->shouldNotHaveReceived('predictNoShowBatch');
    }

    public function test_mis_citas_uses_only_the_verified_patient_across_all_pages_and_in_ml(): void
    {
        $initial = $this->scanRequest();
        $firstCursor = ['id' => ['S' => 'first-page-end']];
        $emptyCursor = ['id' => ['S' => 'empty-page-end']];
        $this->dynamo->shouldReceive('scan')->once()->ordered()->with($initial)->andReturn(new Result([
            'Items' => [$this->row('first-own', self::PATIENT)],
            'LastEvaluatedKey' => $firstCursor,
        ]));
        $this->dynamo->shouldReceive('scan')->once()->ordered()->with($initial + ['ExclusiveStartKey' => $firstCursor])
            ->andReturn(new Result(['Items' => [], 'LastEvaluatedKey' => $emptyCursor]));
        $this->dynamo->shouldReceive('scan')->once()->ordered()->with($initial + ['ExclusiveStartKey' => $emptyCursor])
            ->andReturn(new Result(['Items' => [$this->row('last-own', self::PATIENT), $this->row('unrelated', 'other-patient')]]));
        $ml = Mockery::mock(MlInferenceServiceInterface::class);
        $ml->shouldReceive('checkHealth')->once()->andReturn(['status' => 'UP']);
        $ml->shouldReceive('predictNoShowBatch')->once()->with(Mockery::on(fn (array $batch) =>
            array_column($batch, 'cita_id') === ['first-own', 'last-own']
            && array_column($batch, 'paciente_id') === [self::PATIENT, self::PATIENT]
        ))->andReturn(['predicciones' => []]);
        $this->app->instance(MlInferenceServiceInterface::class, $ml);

        $response = $this->withToken($this->token('PACIENTE', self::PATIENT))
            ->json('GET', self::ENDPOINT.'?pacienteId=other-patient&paciente_id=other-patient', ['paciente_id' => 'body-patient']);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.mlDisponible', true)
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('total', 2)
            ->assertJsonCount(2, 'data.citas')
            ->assertJsonPath('data.citas.0.id', 'first-own')
            ->assertJsonPath('data.citas.1.id', 'last-own')
            ->assertJsonPath('data.citas.0.paciente_id', self::PATIENT)
            ->assertJsonPath('data.citas.1.paciente_id', self::PATIENT)
            ->assertJsonPath('citas', $response->json('data.citas'))
            ->assertDontSee('unrelated')
            ->assertDontSee('other-patient');
    }

    public static function readFailures(): array
    {
        return [
            'first page, debug off' => [false, false],
            'first page, debug on' => [false, true],
            'continuation, debug off' => [true, false],
            'continuation, debug on' => [true, true],
        ];
    }

    #[DataProvider('readFailures')]
    public function test_mis_citas_redacts_read_failures_and_returns_no_appointments_or_ml(bool $continuation, bool $debug): void
    {
        config(['app.debug' => $debug]);
        DynamoDbConnectionManager::setAvailable(false);
        $this->seedInMemory('cached-own', self::PATIENT);
        DynamoDbConnectionManager::setAvailable(true);
        $request = $this->scanRequest();
        if ($continuation) {
            $cursor = ['id' => ['S' => 'partial-own']];
            $this->dynamo->shouldReceive('scan')->once()->ordered()->with($request)->andReturn(new Result([
                'Items' => [$this->row('partial-own', self::PATIENT)],
                'LastEvaluatedKey' => $cursor,
            ]));
            $request['ExclusiveStartKey'] = $cursor;
        }
        $sdkDetail = 'Synthetic DynamoDB SDK diagnostic';
        $this->dynamo->shouldReceive('scan')->once()->ordered()->with($request)
            ->andThrow(new DynamoDbException($sdkDetail, new Command('Scan')));
        $ml = Mockery::spy(MlInferenceServiceInterface::class);
        $this->app->instance(MlInferenceServiceInterface::class, $ml);

        $response = $this->withToken($this->token('PACIENTE', self::PATIENT))->getJson(self::ENDPOINT);

        $ml->shouldNotHaveReceived('checkHealth');
        $ml->shouldNotHaveReceived('predictNoShowBatch');
        $response->assertInternalServerError()
            ->assertDontSee('partial-own')
            ->assertDontSee('cached-own');
        $this->assertFalse(str_contains($response->getContent(), $sdkDetail), 'Response disclosed the synthetic SDK diagnostic.');
        $response->assertExactJson([
            'success' => false,
            'code' => 'CITAS_READ_UNAVAILABLE',
            'error' => 'No se pudieron consultar las citas.',
        ]);
    }

    public function test_mis_citas_preserves_patient_isolation_with_in_memory_storage_and_ml_unavailable(): void
    {
        DynamoDbConnectionManager::setAvailable(false);
        $this->seedInMemory('first-patient-cita', self::PATIENT);
        $this->seedInMemory('second-patient-cita', 'other-patient');
        $this->dynamo->shouldNotReceive('scan');
        $ml = Mockery::mock(MlInferenceServiceInterface::class);
        $ml->shouldReceive('checkHealth')->twice()->andThrow(new RuntimeException('Synthetic ML outage'));
        $ml->shouldNotReceive('predictNoShowBatch');
        $this->app->instance(MlInferenceServiceInterface::class, $ml);

        foreach ([self::PATIENT => 'first-patient-cita', 'other-patient' => 'second-patient-cita'] as $patient => $id) {
            $this->withToken($this->token('PACIENTE', $patient))->getJson(self::ENDPOINT)
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.mlDisponible', false)
                ->assertJsonCount(1, 'data.citas')
                ->assertJsonPath('data.citas.0.id', $id)
                ->assertJsonPath('data.citas.0.paciente_id', $patient)
                ->assertJsonPath('data.citas.0.probabilidadNoShow', null)
                ->assertJsonPath('data.citas.0.nivelRiesgo', null)
                ->assertJsonPath('data.citas.0.accionRecomendada', null)
                ->assertJsonPath('data.citas.0.datosEntrenamientoSinteticos', true);
        }
    }

    public function test_staff_list_keeps_its_role_restriction_and_existing_single_scan(): void
    {
        $this->dynamo->shouldReceive('scan')->once()->with(['TableName' => 'citas'])->andReturn(new Result([
            'Items' => [$this->row('staff-first', 'other-patient')],
            'LastEvaluatedKey' => ['id' => ['S' => 'staff-first']],
        ]));
        $ml = Mockery::mock(MlInferenceServiceInterface::class);
        $ml->shouldReceive('checkHealth')->once()->andThrow(new RuntimeException('Synthetic ML outage'));
        $this->app->instance(MlInferenceServiceInterface::class, $ml);

        $this->withToken($this->token('PACIENTE', self::PATIENT))->getJson('/api/agendamiento/citas')
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN_ROLE');
        $this->withToken($this->token('RECEPCIONISTA'))->getJson('/api/agendamiento/citas')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.mlDisponible', false)
            ->assertJsonPath('data.citas.0.id', 'staff-first');
    }

    private function token(string $role, mixed $patient = null): string
    {
        $claims = [
            'iss' => 'http://localhost:8180/realms/dental-platform',
            'aud' => 'ms3-agenda-stock',
            'sub' => 'synthetic-user',
            'realm_access' => ['roles' => [$role]],
            'exp' => time() + 3600,
        ];
        if ($patient !== null) {
            $claims['paciente_id'] = $patient;
        }

        return JWT::encode($claims, KeycloakAuthMiddleware::DEFAULT_DEV_SECRET, 'HS256');
    }

    private function scanRequest(): array
    {
        return [
            'TableName' => 'citas',
            'FilterExpression' => 'paciente_id = :paciente',
            'ExpressionAttributeValues' => [':paciente' => ['S' => self::PATIENT]],
        ];
    }

    private function row(string $id, string $patient): array
    {
        return (new Marshaler)->marshalItem([
            'id' => $id,
            'paciente_id' => $patient,
            'odontologo_id' => 'dentist-test',
            'consultorio_id' => 'room-test',
            'fecha_hora' => '2026-12-01 10:00:00',
        ]);
    }

    private function seedInMemory(string $id, string $patient): void
    {
        $this->app->make(CitaRepositoryInterface::class)->save(new Cita(
            id: $id,
            idempotencyKey: 'test-'.$id,
            odontologoId: 'dentist-test',
            consultorioId: 'room-test',
            pacienteId: $patient,
            fechaHora: '2026-12-01 10:00:00',
        ));
    }
}
