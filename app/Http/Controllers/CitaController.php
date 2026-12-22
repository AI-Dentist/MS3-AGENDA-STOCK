<?php

namespace App\Http\Controllers;

use App\Application\UseCases\AgendarCitaUseCase;
use App\Application\UseCases\CancelarCitaUseCase;
use App\Application\UseCases\CompletarCitaYDescontarStockUseCase;
use App\Application\UseCases\ReprogramarCitaUseCase;
use App\Domain\Entities\Cita;
use App\Domain\Exceptions\CitaCollisionException;
use App\Domain\Repositories\CitaRepositoryInterface;
use App\Domain\Services\CitaFeatureExtractor;
use App\Domain\Services\MlInferenceServiceInterface;
use App\Infrastructure\Persistence\DynamoDB\DynamoDbCitaRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

class CitaController extends Controller
{
    private CitaFeatureExtractor $featureExtractor;

    public function __construct(
        private AgendarCitaUseCase $agendarCitaUseCase,
        private CancelarCitaUseCase $cancelarCitaUseCase,
        private ReprogramarCitaUseCase $reprogramarCitaUseCase,
        private CitaRepositoryInterface $citaRepository,
        private MlInferenceServiceInterface $mlService,
        ?CitaFeatureExtractor $featureExtractor = null
    ) {
        $this->featureExtractor = $featureExtractor ?? new CitaFeatureExtractor();
    }

    public function index(): JsonResponse
    {
        return $this->listResponse($this->citaRepository->findAll());
    }

    public function misCitas(Request $request): JsonResponse
    {
        $jwtPayload = $request->attributes->get('jwt_payload');
        $pacienteId = $jwtPayload['paciente_id'] ?? null;

        if (! is_string($pacienteId) || trim($pacienteId) === '') {
            return response()->json([
                'success' => false,
                'code' => 'FORBIDDEN_CLAIM',
                'error' => 'Acceso denegado: El token de autenticación no contiene un claim paciente_id válido.',
                'timestamp' => now()->toIso8601String(),
            ], 403);
        }

        $pacienteId = trim($pacienteId);
        try {
            $citas = $this->citaRepository instanceof DynamoDbCitaRepository
                ? $this->citaRepository->findByPacienteId($pacienteId)
                : $this->citaRepository->findAll();
        } catch (Throwable) {
            return response()->json([
                'success' => false,
                'code' => 'CITAS_READ_UNAVAILABLE',
                'error' => 'No se pudieron consultar las citas.',
            ], 500);
        }

        $pacienteCitas = array_values(array_filter($citas, fn (Cita $cita) => $cita->pacienteId === $pacienteId));

        return $this->listResponse($pacienteCitas);
    }

    /** @param array<Cita> $citas */
    private function listResponse(array $citas): JsonResponse
    {
        $citasArray = array_map(fn ($cita) => $cita->toArray(), $citas);

        $mlDisponible = false;
        $predictionsByCitaId = [];
        $featuresImputadasByCitaId = [];

        // Extraer features compartidas usando CitaFeatureExtractor (S6/S7)
        $batchPayload = [];
        foreach ($citas as $citaEntity) {
            $extracted = $this->featureExtractor->extract($citaEntity, $citas);
            $batchPayload[] = $extracted['payload'];
            $featuresImputadasByCitaId[$citaEntity->id] = $extracted['featuresImputadas'];
        }

        try {
            $health = $this->mlService->checkHealth();
            $mlDisponible = ($health['status'] ?? '') === 'UP';

            if (! empty($batchPayload)) {
                $batchResult = $this->mlService->predictNoShowBatch($batchPayload);
                $mlDisponible = true;
                foreach ($batchResult['predicciones'] ?? [] as $pred) {
                    $cid = $pred['cita_id'] ?? null;
                    if ($cid) {
                        $predictionsByCitaId[$cid] = $pred;
                    }
                }
            }
        } catch (Throwable $e) {
            $mlDisponible = false;
        }

        $enrichedCitas = array_map(function ($cita) use ($mlDisponible, $predictionsByCitaId, $featuresImputadasByCitaId) {
            $cid = $cita['id'];
            $imputadas = $featuresImputadasByCitaId[$cid] ?? ['edad', 'anticipacionReserva'];

            if ($mlDisponible) {
                $pred = $predictionsByCitaId[$cid] ?? [];
                $prob = $pred['probabilidadNoShow'] ?? $pred['probabilidad_inasistencia'] ?? null;
                $risk = $pred['nivelRiesgo'] ?? $pred['nivel_riesgo'] ?? null;
                $accion = $pred['accionRecomendada'] ?? $pred['recomendacion_operativa'] ?? null;
                $predImputadas = $pred['featuresImputadas'] ?? [];

                $cita['probabilidadNoShow'] = $prob;
                $cita['nivelRiesgo'] = $risk;
                $cita['accionRecomendada'] = $accion;
                $cita['featuresImputadas'] = array_values(array_unique(array_merge($imputadas, $predImputadas)));
                $cita['datosEntrenamientoSinteticos'] = true;
            } else {
                $cita['probabilidadNoShow'] = null;
                $cita['nivelRiesgo'] = null;
                $cita['accionRecomendada'] = null;
                $cita['featuresImputadas'] = $imputadas;
                $cita['datosEntrenamientoSinteticos'] = true;
            }

            return $cita;
        }, $citasArray);

        return response()->json([
            'success' => true,
            'data' => [
                'citas' => $enrichedCitas,
                'total' => count($enrichedCitas),
                'mlDisponible' => $mlDisponible,
            ],
            'citas' => $enrichedCitas,
            'total' => count($enrichedCitas),
            'timestamp' => now()->toIso8601String(),
        ], 200);
    }

    public function show(string $id): JsonResponse
    {
        $cita = $this->citaRepository->findById($id);
        if (! $cita) {
            return response()->json([
                'success' => false,
                'error' => "Cita no encontrada con ID: {$id}.",
                'code' => 'NOT_FOUND',
                'timestamp' => now()->toIso8601String(),
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $cita->toArray(),
            'timestamp' => now()->toIso8601String(),
        ], 200);
    }

    /** True si el token no tiene ningún rol de personal (solo PACIENTE). */
    private function isPatientOnly(Request $request): bool
    {
        $roles = array_map(
            fn ($r) => strtoupper(str_replace('ROLE_', '', trim((string) $r))),
            (array) $request->attributes->get('user_roles', [])
        );
        $staff = array_intersect($roles, ['ADMIN', 'RECEPCIONISTA', 'ODONTOLOGO', 'DENTISTA']);

        return in_array('PACIENTE', $roles, true) && empty($staff);
    }

    private function verifiedPatientId(Request $request): ?string
    {
        $claim = ($request->attributes->get('jwt_payload') ?? [])['paciente_id'] ?? null;

        return is_string($claim) && trim($claim) !== '' ? trim($claim) : null;
    }

    private function forbiddenClaim(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'FORBIDDEN_CLAIM',
            'error' => 'Acceso denegado: El token de autenticación no contiene un claim paciente_id válido.',
            'timestamp' => now()->toIso8601String(),
        ], 403);
    }

    public function store(Request $request): JsonResponse
    {
        $patientOnly = $this->isPatientOnly($request);
        $verifiedPatient = null;
        if ($patientOnly) {
            $verifiedPatient = $this->verifiedPatientId($request);
            if ($verifiedPatient === null) {
                return $this->forbiddenClaim();
            }
        }

        $idempotencyKey = $request->header('Idempotency-Key') ?? $request->header('X-Idempotency-Key');

        if (! $idempotencyKey) {
            return response()->json([
                'success' => false,
                'error' => 'El encabezado Idempotency-Key o X-Idempotency-Key es obligatorio.',
                'code' => 'MISSING_IDEMPOTENCY_KEY',
                'timestamp' => now()->toIso8601String(),
            ], 400);
        }

        // Normalización adaptativa de parámetros (admite snake_case nativo y camelCase OpenAPI)
        $odontologoId = $request->input('odontologo_id') ?? $request->input('odontologoId');
        $consultorioId = $request->input('consultorio_id') ?? $request->input('consultorioId') ?? ($request->filled('sillonNumero') ? 'con-' . $request->input('sillonNumero') : null);
        $pacienteId = $request->input('paciente_id') ?? $request->input('pacienteId');
        if ($patientOnly) {
            // El paciente nunca puede agendar a nombre de otro: se ignora lo enviado en el cuerpo.
            $pacienteId = $verifiedPatient;
        }
        $fechaHora = $request->input('fecha_hora') ?? $request->input('fechaHoraInicio') ?? $request->input('fechaHora');

        $data = [
            'odontologo_id' => $odontologoId,
            'consultorio_id' => $consultorioId,
            'paciente_id' => $pacienteId,
            'fecha_hora' => $fechaHora,
        ];

        $validator = validator($data, [
            'odontologo_id' => 'required|string',
            'consultorio_id' => 'required|string',
            'paciente_id' => 'required|string',
            'fecha_hora' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Error de validación de campos para la cita.',
                'code' => 'INVALID_APPOINTMENT_DATA',
                'errors' => $validator->errors(),
                'timestamp' => now()->toIso8601String(),
            ], 422);
        }

        $validated = $validator->validated();

        try {
            $resultado = $this->agendarCitaUseCase->execute($validated, $idempotencyKey);

            return response()->json([
                'success' => true,
                'data' => $resultado['cita'],
                'idempotente' => $resultado['idempotente'],
                'mensaje' => $resultado['mensaje'],
                'timestamp' => now()->toIso8601String(),
            ], $resultado['idempotente'] ? 200 : 201);
        } catch (CitaCollisionException $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'SCHEDULE_COLLISION',
                'timestamp' => now()->toIso8601String(),
            ], 409);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'INVALID_APPOINTMENT_DATA',
                'timestamp' => now()->toIso8601String(),
            ], 422);
        }
    }

    public function cancelar(string $id, Request $request): JsonResponse
    {
        if ($this->isPatientOnly($request)) {
            $verifiedPatient = $this->verifiedPatientId($request);
            if ($verifiedPatient === null) {
                return $this->forbiddenClaim();
            }
            $existing = $this->citaRepository->findById($id);
            if ($existing === null || $existing->pacienteId !== $verifiedPatient) {
                return response()->json([
                    'success' => false,
                    'error' => "Cita no encontrada con ID: {$id}.",
                    'code' => 'NOT_FOUND',
                    'timestamp' => now()->toIso8601String(),
                ], 404);
            }
        }

        try {
            $resultado = $this->cancelarCitaUseCase->execute($id);

            return response()->json([
                'success' => true,
                'data' => $resultado['cita'],
                'mensaje' => $resultado['mensaje'],
                'timestamp' => now()->toIso8601String(),
            ], 200);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'NOT_FOUND',
                'timestamp' => now()->toIso8601String(),
            ], 404);
        }
    }

    public function reprogramar(string $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nueva_fecha_hora' => 'required|string',
        ]);

        try {
            $resultado = $this->reprogramarCitaUseCase->execute($id, $validated['nueva_fecha_hora']);

            return response()->json([
                'success' => true,
                'data' => $resultado['cita'],
                'mensaje' => $resultado['mensaje'],
                'timestamp' => now()->toIso8601String(),
            ], 200);
        } catch (CitaCollisionException $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'SCHEDULE_COLLISION',
                'timestamp' => now()->toIso8601String(),
            ], 409);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'INVALID_OPERATION',
                'timestamp' => now()->toIso8601String(),
            ], 400);
        }
    }

    public function completar(string $id, Request $request, CompletarCitaYDescontarStockUseCase $useCase): JsonResponse
    {
        $insumos = $request->input('insumos', []);
        $motivo = $request->input('motivo');
        $usuarioId = $request->attributes->get('user_id') ?? $request->header('X-User-Id');

        try {
            $resultado = $useCase->execute($id, $insumos, $usuarioId, $motivo);

            return response()->json([
                'success' => true,
                'data' => $resultado['cita'],
                'insumos_descontados' => $resultado['insumos_descontados'],
                'movimientos' => $resultado['movimientos'],
                'mensaje' => $resultado['mensaje'],
                'timestamp' => now()->toIso8601String(),
            ], 200);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'COMPLETION_ERROR',
                'timestamp' => now()->toIso8601String(),
            ], 400);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'error' => 'Error al completar cita y descontar inventario: '.$e->getMessage(),
                'code' => 'INTERNAL_TRANSACTION_ERROR',
                'timestamp' => now()->toIso8601String(),
            ], 500);
        }
    }

    public function noAsistio(string $id): JsonResponse
    {
        $cita = $this->citaRepository->findById($id);
        if (! $cita) {
            return response()->json([
                'success' => false,
                'error' => "Cita no encontrada con ID: {$id}.",
                'code' => 'NOT_FOUND',
                'timestamp' => now()->toIso8601String(),
            ], 404);
        }

        try {
            $cita->marcarNoAsistio();
            $this->citaRepository->updateEstado($id, Cita::ESTADO_NO_ASISTIO);

            return response()->json([
                'success' => true,
                'data' => $cita->toArray(),
                'mensaje' => 'Cita marcada como NO ASISTIÓ exitosamente.',
                'timestamp' => now()->toIso8601String(),
            ], 200);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'INVALID_STATE_TRANSITION',
                'timestamp' => now()->toIso8601String(),
            ], 400);
        }
    }
}
