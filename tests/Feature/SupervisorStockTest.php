<?php

namespace Tests\Feature;

use App\Infrastructure\Persistence\DynamoDB\DynamoDbConnectionManager;
use Aws\DynamoDb\DynamoDbClient;
use Aws\Result;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Dotenv\Repository\RepositoryInterface;
use Firebase\JWT\JWT;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class SupervisorStockTest extends TestCase
{
    private const URI = '/api/agendamiento/internal/supervisor/stock-shortages';
    private const ISSUER = 'https://keycloak.example.invalid/realms/test';
    private const SECRET = 'synthetic-supervisor-test-signing-key-not-for-production';
    private const ROLE = 'supervisor-stock-read';
    private const UNAVAILABLE = ['error' => 'Stock evidence unavailable.'];

    private array $previous = [];
    private DynamoDbClient $dynamo;
    private RepositoryInterface $environment;

    protected function setUp(): void
    {
        parent::setUp();
        // The offline runner exports DYNAMODB_ENDPOINT=false before Laravel boots.
        $this->environment = RepositoryBuilder::createWithDefaultAdapters()->addAdapter(PutenvAdapter::class)->make();
        foreach ([
            'KEYCLOAK_ISSUER_URI' => self::ISSUER,
            'KEYCLOAK_AUDIENCE' => 'ms3-test',
            'KEYCLOAK_PUBLIC_KEY' => self::SECRET,
            'KEYCLOAK_ALGORITHM' => 'HS256',
            'KEYCLOAK_DEV_SECRET' => self::SECRET,
            'ENFORCE_KEYCLOAK_IN_TESTS' => 'false',
            'DYNAMODB_ENDPOINT' => 'http://127.0.0.1:9',
            'DYNAMODB_FALLBACK_MEMORY' => 'true',
        ] as $name => $value) {
            $this->previous[$name] = $this->environment->get($name);
            $this->environment->set($name, $value);
        }
        config(['supervisor.stock_azp' => 'erp-supervisor', 'supervisor.stock_subject' => 'service-account-id']);
        DynamoDbConnectionManager::setAvailable(true);
        $this->dynamo = Mockery::mock(DynamoDbClient::class);
        $this->app->instance(DynamoDbClient::class, $this->dynamo);
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $value) {
            $value === null ? $this->environment->clear($name) : $this->environment->set($name, $value);
        }
        DynamoDbConnectionManager::reset();
        parent::tearDown();
    }

    public function test_counts_equal_and_below_threshold_across_all_pages_including_empty_pages(): void
    {
        $this->page(['Items' => [self::item(3, 3), self::item(4, 3)], 'LastEvaluatedKey' => self::key('first')]);
        $this->page(['Items' => [], 'LastEvaluatedKey' => self::key('empty')], 'first');
        $this->page(['Items' => [self::item(0, 2)], 'LastEvaluatedKey' => []], 'empty');

        $this->getJson(self::URI, $this->bearer())->assertOk()->assertExactJson(['shortageCount' => 2]);
    }

    public function test_complete_empty_scan_returns_zero_without_falling_back_to_seeded_stock(): void
    {
        $this->page(['Items' => [], 'Count' => 0, 'ScannedCount' => 0]);
        $this->getJson(self::URI, $this->bearer())->assertOk()->assertExactJson(['shortageCount' => 0]);
    }

    public function test_later_page_failure_does_not_publish_a_partial_count(): void
    {
        $this->page(['Items' => [self::item(0, 3)], 'LastEvaluatedKey' => self::key('first')]);
        $this->page(new RuntimeException('Synthetic sensitive transport details'), 'first');
        $this->getJson(self::URI, $this->bearer())->assertStatus(503)->assertExactJson(self::UNAVAILABLE);
    }

    #[TestWith([[]])]
    #[TestWith([['Items' => null]])]
    #[TestWith([['Items' => [['stock_actual' => ['N' => '1']]]]])]
    #[TestWith([['Items' => [['stock_actual' => ['S' => '1'], 'stock_minimo' => ['N' => '2']]]]])]
    #[TestWith([['Items' => [['stock_actual' => ['N' => '1.5'], 'stock_minimo' => ['N' => '2']]]]])]
    #[TestWith([['Items' => [], 'Count' => 1]])]
    #[TestWith([['Items' => [], 'LastEvaluatedKey' => null]])]
    #[TestWith([['Items' => [], 'LastEvaluatedKey' => ['id' => ['S' => 'first']]]])]
    public function test_malformed_or_incomplete_later_page_is_unavailable(array $page): void
    {
        $this->page(['Items' => [self::item(0, 3)], 'LastEvaluatedKey' => self::key('first')]);
        $this->page($page, 'first');
        $this->getJson(self::URI, $this->bearer())->assertStatus(503)->assertExactJson(self::UNAVAILABLE);
    }

    #[TestWith(['false', true])]
    #[TestWith(['', true])]
    #[TestWith(['http://127.0.0.1:9', false])]
    public function test_disabled_or_unavailable_dynamo_never_scans_or_falls_back(string $endpoint, bool $available): void
    {
        $this->environment->set('DYNAMODB_ENDPOINT', $endpoint);
        DynamoDbConnectionManager::setAvailable($available);
        $this->dynamo->shouldNotReceive('scan');
        $this->getJson(self::URI, $this->bearer())->assertStatus(503)->assertExactJson(self::UNAVAILABLE);
    }

    #[TestWith([['azp' => 'ERP-supervisor']])]
    #[TestWith([['sub' => 'human-user']])]
    #[TestWith([['azp' => null]])]
    #[TestWith([['sub' => null]])]
    #[TestWith([['realm_access' => ['roles' => []]]])]
    #[TestWith([['realm_access' => ['roles' => ['ADMIN']]]])]
    #[TestWith([['realm_access' => ['roles' => ['supervisor-stock-read', 'ADMIN']]]])]
    #[TestWith([['realm_access' => ['roles' => ['ROLE_supervisor-stock-read']]]])]
    public function test_requires_exact_signed_identity_and_exclusive_role(array $claims): void
    {
        $this->dynamo->shouldNotReceive('scan');
        $this->getJson(self::URI, $this->bearer($claims) + ['X-User-Roles' => self::ROLE])
            ->assertForbidden()->assertExactJson(['error' => 'Forbidden.']);
    }

    #[TestWith(['stock_azp', null])]
    #[TestWith(['stock_subject', ''])]
    public function test_missing_identity_configuration_fails_closed(string $key, ?string $value): void
    {
        config(["supervisor.$key" => $value]);
        $this->dynamo->shouldNotReceive('scan');
        $this->getJson(self::URI, $this->bearer())->assertForbidden()->assertExactJson(['error' => 'Forbidden.']);
    }

    #[TestWith([['iss' => 'https://other.example.invalid'], false])]
    #[TestWith([['aud' => ['other-service']], false])]
    #[TestWith([[], true])]
    public function test_requires_authentication_by_existing_keycloak_middleware(array $claims, bool $wrongSignature): void
    {
        $this->dynamo->shouldNotReceive('scan');
        $this->getJson(self::URI, $this->bearer($claims, $wrongSignature))->assertUnauthorized()->assertJsonPath('code', 'INVALID_TOKEN');
    }

    public function test_development_signing_fallback_cannot_authorize_this_route(): void
    {
        $this->environment->set('KEYCLOAK_PUBLIC_KEY', 'false');
        $this->dynamo->shouldNotReceive('scan');
        $this->getJson(self::URI, $this->bearer())->assertForbidden()->assertExactJson(['error' => 'Forbidden.']);
    }

    public function test_neither_test_resolver_nor_role_header_substitutes_for_a_bearer(): void
    {
        $this->dynamo->shouldNotReceive('scan');
        $this->getJson(self::URI)->assertUnauthorized()->assertExactJson(['error' => 'Unauthorized.']);
        $this->getJson(self::URI, ['X-User-Roles' => self::ROLE])->assertUnauthorized()->assertJsonPath('code', 'UNAUTHORIZED_SPOOF_ATTEMPT');
    }

    public function test_sibling_appointment_authorization_preserves_human_access_but_not_service_access(): void
    {
        $uri = '/api/agendamiento/citas';
        $this->getJson($uri, $this->bearer(['sub' => 'human-admin', 'realm_access' => ['roles' => ['ADMIN']]]))->assertOk()->assertJsonPath('success', true);
        $this->getJson($uri, $this->bearer())->assertForbidden()->assertJsonPath('code', 'FORBIDDEN_ROLE');
    }

    private function bearer(array $claims = [], bool $wrongSignature = false): array
    {
        $token = JWT::encode($claims + [
            'iss' => self::ISSUER, 'aud' => 'ms3-test', 'azp' => 'erp-supervisor', 'sub' => 'service-account-id',
            'realm_access' => ['roles' => [self::ROLE]], 'exp' => time() + 600,
        ], ($wrongSignature ? 'wrong-' : '').self::SECRET, 'HS256');

        return ['Authorization' => 'Bearer '.$token];
    }

    private function page(array|RuntimeException $page, ?string $after = null): void
    {
        $args = ['TableName' => 'insumos', 'ConsistentRead' => true, 'ProjectionExpression' => 'stock_actual, stock_minimo'];
        if ($after !== null) {
            $args['ExclusiveStartKey'] = self::key($after);
        }
        $expectation = $this->dynamo->shouldReceive('scan')->once()->ordered()->with($args);
        $page instanceof RuntimeException ? $expectation->andThrow($page) : $expectation->andReturn(new Result($page));
    }

    private static function key(string $id): array
    {
        return ['id' => ['S' => $id]];
    }

    private static function item(int $actual, int $minimum): array
    {
        return ['stock_actual' => ['N' => (string) $actual], 'stock_minimo' => ['N' => (string) $minimum]];
    }
}
