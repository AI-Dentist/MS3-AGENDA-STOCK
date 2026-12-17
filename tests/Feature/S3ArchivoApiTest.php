<?php

namespace Tests\Feature;

use Aws\S3\S3Client;
use Firebase\JWT\JWT;
use Illuminate\Support\Env;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class S3ArchivoApiTest extends TestCase
{
    private const UPLOAD = '/api/agendamiento/archivos/presign-upload';
    private const DOWNLOAD = '/api/agendamiento/archivos/presign-download';
    private const KEY = 'radiografias/2026/11/550e8400-e29b-41d4-a716-446655440000-foto.png';
    private const BUCKET = 'synthetic-ms3-test-bucket';
    private const UPLOAD_BODY = [
        'categoria' => 'radiografias',
        'nombreArchivo' => '../synthetic/foto.PNG',
        'contentType' => 'image/png',
        'tamanoBytes' => 1024,
    ];

    private array $previousEnv = [];
    private string $jwtKey;
    private int $clientResolutions = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->jwtKey = bin2hex(random_bytes(32));
        $env = Env::getRepository();
        foreach ([
            'ENFORCE_KEYCLOAK_IN_TESTS' => 'true',
            'KEYCLOAK_PUBLIC_KEY' => $this->jwtKey,
            'KEYCLOAK_ALGORITHM' => 'HS256',
            'KEYCLOAK_ISSUER_URI' => 'https://auth.example.invalid/realms/synthetic',
            'KEYCLOAK_AUDIENCE' => 'synthetic-ms3',
        ] as $name => $value) {
            $this->previousEnv[$name] = $env->get($name);
            $env->set($name, $value);
        }

        $this->app->bind(S3Client::class, function () {
            $this->clientResolutions++;
            throw new \RuntimeException('synthetic client failure canary');
        });
    }

    protected function tearDown(): void
    {
        $env = Env::getRepository();
        foreach ($this->previousEnv as $name => $value) {
            if ($value !== null) {
                $env->set($name, $value);
            } else {
                $env->clear($name);
            }
        }
        parent::tearDown();
    }

    private function authenticate(array $roles = ['ADMIN']): void
    {
        $this->withToken(JWT::encode([
            'iss' => 'https://auth.example.invalid/realms/synthetic',
            'aud' => 'synthetic-ms3',
            'sub' => 'synthetic-staff',
            'realm_access' => ['roles' => $roles],
            'exp' => time() + 3600,
        ], $this->jwtKey, 'HS256'));
    }

    private function assertError(TestResponse $response, int $status, string $code, string $message): void
    {
        $response->assertStatus($status)->assertExactJson([
            'success' => false,
            'code' => $code,
            'error' => $message,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    public function test_both_routes_require_authentication_and_reject_unpermitted_roles(): void
    {
        $this->postJson(self::UPLOAD, self::UPLOAD_BODY)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHORIZED');
        $this->getJson(self::DOWNLOAD.'?key='.self::KEY)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHORIZED');

        $this->authenticate(['PACIENTE']);
        $this->postJson(self::UPLOAD, self::UPLOAD_BODY)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN_ROLE');
        $this->getJson(self::DOWNLOAD.'?key='.self::KEY)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN_ROLE');
        $this->assertSame(0, $this->clientResolutions);
    }

    public static function invalidUploads(): array
    {
        $categoryRequired = "El parámetro 'categoria' es obligatorio y debe ser una cadena de texto.";
        $filenameRequired = "El nombre del archivo ('nombreArchivo') es obligatorio y no puede estar vacío.";
        $typeRequired = "El parámetro 'contentType' es obligatorio y debe ser una cadena de texto.";
        $sizeRequired = "El parámetro 'tamanoBytes' es obligatorio y debe ser un número entero sin decimales.";
        $sizeRange = 'El tamaño del archivo debe ser mayor a 0 y no exceder 25 MB (26214400 bytes).';

        return [
            'missing category' => ['categoria', null, 'INVALID_CATEGORY', $categoryRequired],
            'array category' => ['categoria', ['radiografias'], 'INVALID_CATEGORY', $categoryRequired],
            'unsupported category' => ['categoria', 'facturas', 'INVALID_CATEGORY', 'Categoría inválida: facturas. Permitidas: radiografias, documentos, comprobantes'],
            'missing filename' => ['nombreArchivo', null, 'INVALID_FILENAME', $filenameRequired],
            'blank filename' => ['nombreArchivo', '   ', 'INVALID_FILENAME', $filenameRequired],
            'array filename' => ['nombreArchivo', ['foto.png'], 'INVALID_FILENAME', $filenameRequired],
            'missing content type' => ['contentType', null, 'INVALID_CONTENT_TYPE', $typeRequired],
            'array content type' => ['contentType', ['image/jpeg'], 'INVALID_CONTENT_TYPE', $typeRequired],
            'unsupported content type' => ['contentType', 'text/plain', 'INVALID_CONTENT_TYPE', 'Tipo de contenido inválido: text/plain. Permitidos: image/jpeg, image/png, application/pdf'],
            'missing size' => ['tamanoBytes', null, 'INVALID_FILE_SIZE', $sizeRequired],
            'zero size' => ['tamanoBytes', 0, 'INVALID_FILE_SIZE', $sizeRange],
            'oversize' => ['tamanoBytes', 26214401, 'INVALID_FILE_SIZE', $sizeRange],
            'fractional size' => ['tamanoBytes', 1024.5, 'INVALID_FILE_SIZE', $sizeRequired],
            'fractional string size' => ['tamanoBytes', '2048.75', 'INVALID_FILE_SIZE', $sizeRequired],
            'boolean size' => ['tamanoBytes', true, 'INVALID_FILE_SIZE', $sizeRequired],
            'array size' => ['tamanoBytes', [1024], 'INVALID_FILE_SIZE', $sizeRequired],
        ];
    }

    #[DataProvider('invalidUploads')]
    public function test_invalid_uploads_are_rejected_before_signing(string $field, mixed $value, string $code, string $message): void
    {
        $payload = self::UPLOAD_BODY;
        if ($value === null) {
            unset($payload[$field]);
        } else {
            $payload[$field] = $value;
        }
        config(['services.s3.bucket' => self::BUCKET]);
        $this->authenticate();

        $this->assertError($this->postJson(self::UPLOAD, $payload), 422, $code, $message);
        $this->assertSame(0, $this->clientResolutions);
    }

    public function test_upload_requires_explicit_bucket_before_resolving_s3(): void
    {
        $this->authenticate();
        foreach ([null, '', '   ', false] as $bucket) {
            config(['services.s3.bucket' => $bucket]);
            $this->assertError($this->postJson(self::UPLOAD, self::UPLOAD_BODY), 503, 'STORAGE_SIGNING_ERROR', 'Error al generar la URL prefirmada de almacenamiento.');
        }
        $this->assertSame(0, $this->clientResolutions);
    }

    public function test_client_failure_returns_generic_error_without_internal_details(): void
    {
        config(['services.s3.bucket' => self::BUCKET]);
        $this->authenticate();

        $this->assertError($this->postJson(self::UPLOAD, self::UPLOAD_BODY), 503, 'STORAGE_SIGNING_ERROR', 'Error al generar la URL prefirmada de almacenamiento.');
        $this->assertSame(1, $this->clientResolutions);
    }

    public function test_allowed_roles_receive_a_post_policy_bound_to_the_configured_bucket(): void
    {
        config(['services.s3.bucket' => ' '.self::BUCKET.' ']);
        $this->app->instance(S3Client::class, new S3Client([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'synthetic-key', 'secret' => 'synthetic-secret'],
        ]));

        foreach (['ADMIN' => 1, 'ODONTOLOGO' => 26214400, 'RECEPCIONISTA' => 1024] as $role => $size) {
            $this->authenticate([$role]);
            $response = $this->postJson(self::UPLOAD, array_replace(self::UPLOAD_BODY, ['tamanoBytes' => $size]));
            $response->assertOk()->assertJsonPath('success', true)->assertJsonPath('metodo', 'POST')
                ->assertJsonPath('expiraEnSegundos', 300);
            $key = $response->json('key');
            $fields = $response->json('fields');
            $this->assertMatchesRegularExpression('#^radiografias/\d{4}/(0[1-9]|1[0-2])/[0-9a-fA-F-]{36}-foto\.png$#', $key);
            $this->assertSame($key, $fields['key']);
            $this->assertSame('image/png', $fields['Content-Type']);
            $this->assertArrayHasKey('X-Amz-Signature', $fields);
            $this->assertStringContainsString(self::BUCKET, $response->json('uploadUrl'));
            $conditions = json_decode(base64_decode($fields['Policy']), true, 512, JSON_THROW_ON_ERROR)['conditions'];
            $this->assertContains(['bucket' => self::BUCKET], $conditions);
            $this->assertContains(['key' => $key], $conditions);
            $this->assertContains(['Content-Type' => 'image/png'], $conditions);
            $this->assertContains(['content-length-range', 1, 26214400], $conditions);
        }
    }

    public function test_download_validates_the_key_without_resolving_s3(): void
    {
        $this->authenticate();
        foreach (['', '?key=', '?key[]=x'] as $query) {
            $this->assertError($this->getJson(self::DOWNLOAD.$query), 422, 'MISSING_KEY', "El parámetro 'key' es obligatorio en la consulta.");
        }
        foreach (['../synthetic', 'radiografias\\x', 'bucket/'.self::KEY, str_replace('/11/', '/13/', self::KEY), str_replace('radiografias', 'facturas', self::KEY), self::KEY.'/extra'] as $key) {
            $this->assertError($this->getJson(self::DOWNLOAD.'?key='.rawurlencode($key)), 422, 'INVALID_KEY', "La clave del archivo ('key') es inválida o no cumple con el formato permitido.");
        }
        $this->assertSame(0, $this->clientResolutions);
    }

    public function test_valid_downloads_fail_closed_without_verified_ms2_binding_even_for_admin(): void
    {
        config(['services.s3.bucket' => self::BUCKET]);
        foreach ([['ADMIN'], ['ODONTOLOGO'], ['RECEPCIONISTA'], ['ADMIN', 'ODONTOLOGO']] as $roles) {
            $this->authenticate($roles);
            foreach (['', '&pacienteId=synthetic-patient&odontologoId=synthetic-staff'] as $claimedLink) {
                $this->assertError($this->getJson(self::DOWNLOAD.'?key='.rawurlencode(self::KEY).$claimedLink), 403, 'FORBIDDEN_DOWNLOAD', 'No se pudo verificar la autorización para descargar el archivo.');
            }
        }
        $this->assertSame(0, $this->clientResolutions);
    }
}
