<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AwsComposeBucketTest extends TestCase
{
    public static function bucketSettings(): array
    {
        return [
            'missing' => [null, ''],
            'empty' => ['', ''],
            'configured' => ['example-test-bucket', 'example-test-bucket'],
        ];
    }

    #[DataProvider('bucketSettings')]
    public function test_aws_compose_preserves_optional_bucket_setting(?string $bucket, string $expected): void
    {
        $scratch = sys_get_temp_dir().'/ms3-compose-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($scratch, 0700));

        try {
            self::assertTrue(copy(__DIR__.'/../../deploy/aws/compose.yml', $scratch.'/compose.yml'));

            // Do not inherit application settings or load Docker's real config or a .env file.
            $env = [
                'COMPOSE_DISABLE_ENV_FILE' => '1',
                'APP_KEY' => 'compose-test-only',
                'APP_URL' => 'https://ms3.example.invalid',
                'KEYCLOAK_ISSUER_URI' => 'https://auth.example.invalid/realms/test',
                'KEYCLOAK_BASE_URL' => 'https://auth.example.invalid',
                'KEYCLOAK_REALM' => 'test',
                'KEYCLOAK_AUDIENCE' => 'test',
                'KEYCLOAK_ALGORITHM' => 'RS256',
                'KEYCLOAK_PUBLIC_KEY' => 'compose-test-only',
            ];
            foreach (['PATH', 'SystemRoot', 'ProgramFiles', 'ProgramData'] as $name) {
                if (($value = getenv($name)) !== false) {
                    $env[$name] = $value;
                }
            }
            if ($bucket !== null) {
                $env['AWS_S3_BUCKET'] = $bucket;
            }

            [$versionExit] = $this->compose(['version'], $scratch, $env);
            if ($versionExit !== 0) {
                self::markTestSkipped('Docker Compose CLI is required; no Docker daemon is needed.');
            }

            [$exit, $stdout, $stderr] = $this->compose([
                '-f', 'compose.yml', 'config', '--no-path-resolution', '--format', 'json',
            ], $scratch, $env);

            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            $config = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            $environment = $config['services']['ms3-agenda']['environment'];
            self::assertArrayHasKey('AWS_S3_BUCKET', $environment);
            self::assertSame($expected, $environment['AWS_S3_BUCKET']);
        } finally {
            foreach (['compose.yml', 'stdout', 'stderr'] as $file) {
                if (is_file($scratch.'/'.$file)) {
                    unlink($scratch.'/'.$file);
                }
            }
            rmdir($scratch);
        }
    }

    private function compose(array $args, string $scratch, array $env): array
    {
        $process = @proc_open(['docker', '--config', $scratch, 'compose', ...$args], [
            1 => ['file', $scratch.'/stdout', 'w'],
            2 => ['file', $scratch.'/stderr', 'w'],
        ], $pipes, $scratch, $env);

        if (! is_resource($process)) {
            return [1, '', 'Could not start the Docker CLI.'];
        }

        $exit = proc_close($process);

        return [$exit, file_get_contents($scratch.'/stdout'), file_get_contents($scratch.'/stderr')];
    }
}
