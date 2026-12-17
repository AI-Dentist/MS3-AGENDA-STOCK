<?php

namespace Tests\Feature;

use App\Application\Ports\Ms1BillingPort;
use App\Domain\Entities\Insumo;
use App\Domain\Repositories\CitaRepositoryInterface;
use App\Domain\Repositories\InsumoRepositoryInterface;
use App\Domain\Repositories\MovimientoStockRepositoryInterface;
use App\Http\Middleware\KeycloakAuthMiddleware;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MlClusterAccessTest extends TestCase
{
    private const URL = '/api/agendamiento/ml/clusters';
    private const SIDECAR = 'http://127.0.0.1:8005/batch-cluster/stock';
    private const PATIENT_URL = '/api/agendamiento/ml/cluster-paciente';
    private const PATIENT_SIDECAR = 'http://127.0.0.1:8005/cluster/patient';
    private const PATIENT_INPUT = [
        'paciente_id' => 'synthetic-patient', 'total_citas' => 3,
        'tasa_asistencia' => 0.75, 'dias_promedio_entre_citas' => 30, 'gasto_total_estimado' => 60,
    ];
    private const PATIENT_RESULT = [
        'paciente_id' => 'synthetic-patient', 'cluster_id' => 0, 'segmento' => 'Frecuente y Puntual',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        $this->mock(CitaRepositoryInterface::class)->shouldNotReceive('findAll');
        $this->mock(Ms1BillingPort::class)->shouldNotReceive('getPatientSpending');
    }

    public static function deniedRoles(): array
    {
        return ['patient' => [['PACIENTE']], 'unrelated' => [['CAJERO']], 'no roles' => [[]]];
    }

    #[DataProvider('deniedRoles')]
    public function test_denied_roles_do_not_start_cohort_work(array $roles): void
    {
        $this->mock(InsumoRepositoryInterface::class)->shouldNotReceive('findAll');
        $this->mock(MovimientoStockRepositoryInterface::class)->shouldNotReceive('findAll');
        Http::fake();

        $this->withToken(self::token($roles))->withHeader('X-User-Roles', 'ADMIN')
            ->getJson(self::URL.'?role=ADMIN')->assertForbidden()->assertExactJson([
                'success' => false,
                'error' => 'Acceso denegado: El usuario no cuenta con los roles requeridos (ADMIN, ODONTOLOGO, ASISTENTE, RECEPCIONISTA).',
                'code' => 'FORBIDDEN_ROLE',
                'required_roles' => ['ADMIN', 'ODONTOLOGO', 'ASISTENTE', 'RECEPCIONISTA'],
                'user_roles' => $roles,
                'timestamp' => now()->toIso8601String(),
            ]);
        Http::assertNothingSent();
    }

    public function test_unsigned_requests_do_not_inherit_synthetic_default_roles(): void
    {
        $this->mock(InsumoRepositoryInterface::class)->shouldNotReceive('findAll');
        $this->mock(MovimientoStockRepositoryInterface::class)->shouldNotReceive('findAll');
        Http::fake();

        $this->getJson(self::URL)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHORIZED');
        $this->withToken('invalid')->withHeader('X-User-Roles', 'ADMIN')->getJson(self::URL)
            ->assertUnauthorized()->assertJsonPath('code', 'INVALID_TOKEN');
        Http::assertNothingSent();
    }

    public static function stockRoles(): array
    {
        return ['assistant' => [['ROLE_ASISTENTE']], 'reception and patient' => [[' recepcionista ', 'PACIENTE']]];
    }

    #[DataProvider('stockRoles')]
    public function test_stock_roles_get_only_rotation_and_a_static_patient_placeholder(array $roles): void
    {
        $this->bindStock();
        $stock = [
            'centroides' => [['cluster' => 'Alta Rotación Crítica', 'cluster_id' => 0, 'valores' => ['consumo_mensual' => 12]]],
            'distribucion' => ['Alta Rotación Crítica' => 1, 'Consumo Estándar' => 0, 'Baja Rotación' => 0],
            'asignaciones' => [[
                'insumo_id' => 'ins-synthetic', 'cluster' => 'Alta Rotación Crítica', 'cluster_id' => 0,
                'featuresImputadas' => ['consumo_mensual', 'costo_unitario', 'dias_reabastecimiento'], 'featuresEstimadas' => [],
            ]],
        ];
        $unexpected = ['paciente_id' => 'synthetic-patient'];
        $sidecarStock = $stock;
        $sidecarStock['centroides'][0]['valores'] += $unexpected;
        $sidecarStock['asignaciones'][0]['featuresImputadas'][] = 'synthetic-patient';
        $sidecarStock['asignaciones'][0] += $unexpected;
        Http::fake([self::SIDECAR => Http::response([
            'insumos' => $sidecarStock, 'modeloVersion' => 'K-Means-v2.0', 'pacientes' => $unexpected,
        ] + $unexpected)]);

        $response = $this->withToken(self::token($roles))->withHeader('X-User-Roles', 'ADMIN')->getJson(self::URL);
        $response->assertOk()->assertExactJson([
            'success' => true, 'timestamp' => now()->toIso8601String(),
            'data' => [
                // assertExactJson decodes objects as arrays; the wire type is checked below.
                'pacientes' => ['distribucion' => [], 'asignaciones' => []],
                'stock' => $stock, 'insumos' => $stock, 'modeloVersion' => 'K-Means-v2.0',
                'datosSinteticos' => true, 'datosEntrenamientoSinteticos' => true,
            ],
        ]);
        $this->assertIsObject(json_decode($response->getContent())->data->pacientes->distribucion);
        Http::assertSentCount(1);
        /** @var Request $request */
        [$request] = Http::recorded()->sole();
        $this->assertSame(self::SIDECAR, $request->url());
        $this->assertSame('POST', $request->method());
        $this->assertSame(['insumos' => [[
            'insumo_id' => 'ins-synthetic', 'consumo_mensual' => 4, 'costo_unitario' => 15,
            'dias_reabastecimiento' => 7, 'featuresImputadas' => $stock['asignaciones'][0]['featuresImputadas'],
            'featuresEstimadas' => [],
        ]]], json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_stock_sidecar_failure_never_forwards_body_or_falls_back_to_full_batch(): void
    {
        $this->bindStock();
        Http::fake([self::SIDECAR => Http::response(['paciente_id' => 'synthetic-patient'], 503)]);

        $this->withToken(self::token(['ASISTENTE']))->getJson(self::URL)->assertStatus(503)->assertExactJson([
            'success' => false, 'code' => 'ML_SERVICE_UNAVAILABLE',
            'error' => 'El micro-sidecar de Machine Learning no está disponible: Error en batch-cluster de stock.',
            'timestamp' => now()->toIso8601String(),
        ]);
        Http::assertSentCount(1);
    }

    public static function patientInferenceDeniedRoles(): array
    {
        return self::deniedRoles() + ['reception' => [['RECEPCIONISTA']], 'assistant' => [['ASISTENTE']]];
    }

    #[DataProvider('patientInferenceDeniedRoles')]
    public function test_patient_inference_denies_other_roles_before_calling_sidecar(array $roles): void
    {
        Http::fake([self::PATIENT_SIDECAR => Http::response(self::PATIENT_RESULT)]);

        $this->withToken(self::token($roles))->withHeader('X-User-Roles', 'ADMIN')
            ->postJson(self::PATIENT_URL, self::PATIENT_INPUT)->assertForbidden()->assertExactJson([
                'success' => false,
                'error' => 'Acceso denegado: El usuario no cuenta con los roles requeridos (ADMIN, ODONTOLOGO).',
                'code' => 'FORBIDDEN_ROLE',
                'required_roles' => ['ADMIN', 'ODONTOLOGO'],
                'user_roles' => $roles,
                'timestamp' => now()->toIso8601String(),
            ]);
        Http::assertNothingSent();
    }

    public static function patientInferenceAllowedRoles(): array
    {
        return ['admin' => [[' admin ']], 'odontologist' => [['ODONTOLOGO']], 'alias' => [['ROLE_DENTISTA']]];
    }

    #[DataProvider('patientInferenceAllowedRoles')]
    public function test_patient_inference_preserves_response_for_verified_patient_roles(array $roles): void
    {
        Http::fake([self::PATIENT_SIDECAR => Http::response(self::PATIENT_RESULT)]);

        $this->withToken(self::token($roles))->postJson(self::PATIENT_URL, self::PATIENT_INPUT)
            ->assertOk()->assertExactJson([
                'success' => true, 'data' => self::PATIENT_RESULT, 'timestamp' => now()->toIso8601String(),
            ]);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::PATIENT_SIDECAR
            && $request->method() === 'POST'
            && json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR) === self::PATIENT_INPUT);
    }

    public function test_patient_inference_rejects_an_unverified_token_before_calling_sidecar(): void
    {
        Http::fake();
        $this->withToken('invalid')->withHeader('X-User-Roles', 'ADMIN')
            ->postJson(self::PATIENT_URL, self::PATIENT_INPUT)->assertUnauthorized()->assertJsonPath('code', 'INVALID_TOKEN');
        Http::assertNothingSent();
    }

    private function bindStock(): void
    {
        $this->mock(InsumoRepositoryInterface::class)->shouldReceive('findAll')->once()->andReturn([
            new Insumo('ins-synthetic', 'SYNTHETIC', 'Test Supply', 10, 2, 'Cajas'),
        ]);
        $this->mock(MovimientoStockRepositoryInterface::class)->shouldReceive('findAll')->once()->andReturn([]);
    }

    public static function token(array $roles): string
    {
        return JWT::encode([
            'iss' => 'http://localhost:8180/realms/dental-platform', 'aud' => 'ms3-agenda-stock',
            'sub' => 'synthetic-cluster-user', 'realm_access' => ['roles' => $roles], 'exp' => time() + 3600,
        ], KeycloakAuthMiddleware::DEFAULT_DEV_SECRET, 'HS256');
    }
}
