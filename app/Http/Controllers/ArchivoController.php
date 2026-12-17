<?php

namespace App\Http\Controllers;

use App\Application\UseCases\GenerarPresignedDownloadUseCase;
use App\Application\UseCases\GenerarPresignedUploadUseCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class ArchivoController extends Controller
{
    public function presignUpload(Request $request): JsonResponse
    {
        $categoria = $request->input('categoria');
        if (! $request->has('categoria') || ! is_string($categoria)) {
            return $this->error(422, 'INVALID_CATEGORY', "El parámetro 'categoria' es obligatorio y debe ser una cadena de texto.");
        }
        $categoria = trim($categoria);
        if (! in_array($categoria, GenerarPresignedUploadUseCase::CATEGORIAS_PERMITIDAS, true)) {
            return $this->error(422, 'INVALID_CATEGORY', "Categoría inválida: {$categoria}. Permitidas: ".implode(', ', GenerarPresignedUploadUseCase::CATEGORIAS_PERMITIDAS));
        }

        $nombreArchivo = $request->input('nombreArchivo');
        if (! $request->has('nombreArchivo') || ! is_string($nombreArchivo) || trim($nombreArchivo) === '') {
            return $this->error(422, 'INVALID_FILENAME', "El nombre del archivo ('nombreArchivo') es obligatorio y no puede estar vacío.");
        }
        $nombreArchivo = trim($nombreArchivo);

        $contentType = $request->input('contentType');
        if (! $request->has('contentType') || ! is_string($contentType)) {
            return $this->error(422, 'INVALID_CONTENT_TYPE', "El parámetro 'contentType' es obligatorio y debe ser una cadena de texto.");
        }
        $contentType = trim($contentType);
        if (! in_array($contentType, GenerarPresignedUploadUseCase::CONTENT_TYPES_PERMITIDOS, true)) {
            return $this->error(422, 'INVALID_CONTENT_TYPE', "Tipo de contenido inválido: {$contentType}. Permitidos: ".implode(', ', GenerarPresignedUploadUseCase::CONTENT_TYPES_PERMITIDOS));
        }

        $rawTamano = $request->input('tamanoBytes');
        if (! $request->has('tamanoBytes') || is_array($rawTamano) || is_bool($rawTamano) || is_float($rawTamano) || filter_var($rawTamano, FILTER_VALIDATE_INT) === false) {
            return $this->error(422, 'INVALID_FILE_SIZE', "El parámetro 'tamanoBytes' es obligatorio y debe ser un número entero sin decimales.");
        }
        $tamanoBytesInt = (int) $rawTamano;
        if ($tamanoBytesInt < GenerarPresignedUploadUseCase::MIN_TAMANO_BYTES || $tamanoBytesInt > GenerarPresignedUploadUseCase::MAX_TAMANO_BYTES) {
            return $this->error(422, 'INVALID_FILE_SIZE', 'El tamaño del archivo debe ser mayor a 0 y no exceder 25 MB ('.GenerarPresignedUploadUseCase::MAX_TAMANO_BYTES.' bytes).');
        }

        try {
            $data = app(GenerarPresignedUploadUseCase::class)->execute($categoria, $nombreArchivo, $contentType, $tamanoBytesInt);

            return response()->json([
                'success' => true,
                'data' => $data,
                ...$data,
                'timestamp' => now()->toIso8601String(),
            ], 200);
        } catch (Throwable) {
            return $this->error(503, 'STORAGE_SIGNING_ERROR', 'Error al generar la URL prefirmada de almacenamiento.');
        }
    }

    public function presignDownload(Request $request): JsonResponse
    {
        $key = $request->query('key');
        if (! is_string($key) || trim($key) === '') {
            return $this->error(422, 'MISSING_KEY', "El parámetro 'key' es obligatorio en la consulta.");
        }

        if (! GenerarPresignedDownloadUseCase::isValidKey(trim($key))) {
            return $this->error(422, 'INVALID_KEY', "La clave del archivo ('key') es inválida o no cumple con el formato permitido.");
        }

        // Ni el rol ni los datos de la solicitud prueban el vínculo desde el estudio
        // clínico en MS2 o la asignación vigente del profesional al paciente.
        return $this->error(403, 'FORBIDDEN_DOWNLOAD', 'No se pudo verificar la autorización para descargar el archivo.');
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => $code,
            'error' => $message,
            'timestamp' => now()->toIso8601String(),
        ], $status);
    }
}
