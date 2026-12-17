<?php

namespace App\Application\UseCases;

class GenerarPresignedDownloadUseCase
{
    public const KEY_PATTERN = '#^(radiografias|documentos|comprobantes)/\d{4}/(0[1-9]|1[0-2])/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}-[a-zA-Z0-9_-]+(\.[a-zA-Z0-9]+)?$#';

    /**
     * Valida el formato de la clave, sin otorgar acceso al objeto.
     */
    public static function isValidKey(string $key): bool
    {
        if (str_contains($key, '..') || str_contains($key, '\\')) {
            return false;
        }

        return (bool) preg_match(self::KEY_PATTERN, $key);
    }
}
