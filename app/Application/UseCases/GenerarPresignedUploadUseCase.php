<?php

namespace App\Application\UseCases;

use Aws\S3\PostObjectV4;
use Aws\S3\S3Client;
use Illuminate\Support\Str;
use RuntimeException;

class GenerarPresignedUploadUseCase
{
    public const CATEGORIAS_PERMITIDAS = ['radiografias', 'documentos', 'comprobantes'];
    public const CONTENT_TYPES_PERMITIDOS = ['image/jpeg', 'image/png', 'application/pdf'];
    public const MIN_TAMANO_BYTES = 1;
    public const MAX_TAMANO_BYTES = 26214400; // 25 MB (25 * 1024 * 1024)
    public const EXPIRACION_SEGUNDOS = 300;

    /**
     * Genera la URL prefirmada POST (PostObjectV4) con política S3 que restringe:
     * - content-length-range de 1 a 26214400 bytes (25 MB)
     * - key generada exacta
     * - Content-Type declarado exacto
     * - bucket exacto
     */
    public function execute(string $categoria, string $nombreArchivo, string $contentType, int $tamanoBytes): array
    {
        $bucket = config('services.s3.bucket');
        if (! is_string($bucket) || trim($bucket) === '') {
            throw new RuntimeException('AWS_S3_BUCKET must be configured.');
        }

        $bucket = trim($bucket);
        $s3Client = app(S3Client::class);
        $key = $this->generateKey($categoria, $nombreArchivo);

        $formInputs = [
            'key' => $key,
            'Content-Type' => $contentType,
        ];

        $options = [
            ['bucket' => $bucket],
            ['key' => $key],
            ['Content-Type' => $contentType],
            ['content-length-range', self::MIN_TAMANO_BYTES, self::MAX_TAMANO_BYTES],
        ];

        $postObject = new PostObjectV4(
            $s3Client,
            $bucket,
            $formInputs,
            $options,
            '+'.self::EXPIRACION_SEGUNDOS.' seconds'
        );

        return [
            'key' => $key,
            'uploadUrl' => $postObject->getFormAttributes()['action'] ?? '',
            'metodo' => 'POST',
            'fields' => $postObject->getFormInputs(),
            'expiraEnSegundos' => self::EXPIRACION_SEGUNDOS,
        ];
    }

    /**
     * Genera la clave <categoria>/<yyyy>/<mm>/<uuid>-<sanitized name>.
     */
    public function generateKey(string $categoria, string $nombreArchivo): string
    {
        $yyyy = now()->format('Y');
        $mm = now()->format('m');
        $uuid = (string) Str::uuid();
        $sanitizedName = $this->sanitizeFilename($nombreArchivo);

        return "{$categoria}/{$yyyy}/{$mm}/{$uuid}-{$sanitizedName}";
    }

    public function sanitizeFilename(string $nombreArchivo): string
    {
        $basename = basename(str_replace(['\\', '/'], '/', $nombreArchivo));
        $basename = ltrim($basename, '.');

        $info = pathinfo($basename);
        $filename = $info['filename'] ?? 'archivo';
        $extension = isset($info['extension']) ? strtolower($info['extension']) : '';

        $cleanFilename = preg_replace('/[^a-zA-Z0-9_-]/', '-', $filename);
        $cleanFilename = trim(preg_replace('/-+/', '-', (string) $cleanFilename), '-_');
        if ($cleanFilename === '') {
            $cleanFilename = 'archivo';
        }

        $cleanExtension = preg_replace('/[^a-zA-Z0-9]/', '', $extension);

        return $cleanExtension !== '' ? "{$cleanFilename}.{$cleanExtension}" : $cleanFilename;
    }
}
