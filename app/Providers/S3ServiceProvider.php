<?php

namespace App\Providers;

use Aws\S3\S3Client;
use Illuminate\Support\ServiceProvider;

class S3ServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(S3Client::class, function () {
            // Usar la cadena de credenciales del SDK; no inyectar credenciales estáticas.
            $config = [
                'region' => config('services.s3.region'),
                'version' => 'latest',
            ];

            if ($endpoint = env('AWS_S3_ENDPOINT')) {
                $config['endpoint'] = $endpoint;
                $config['use_path_style_endpoint'] = (bool) env('AWS_S3_USE_PATH_STYLE_ENDPOINT', true);
            }

            return new S3Client($config);
        });
    }
}
