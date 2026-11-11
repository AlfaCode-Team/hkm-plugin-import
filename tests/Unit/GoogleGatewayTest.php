<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Unit;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientResponse;
use PHPUnit\Framework\TestCase;
use Plugins\Import\Infrastructure\Gateways\FirebaseAuthRestClient;
use Plugins\Import\Infrastructure\Gateways\FirestoreRestClient;
use Plugins\Import\Infrastructure\Gateways\ServiceAccountAccessToken;
use Plugins\Import\Infrastructure\Gateways\StaticAccessToken;
use Tests\Plugins\Import\Support\FakeHttpClient;
use Tests\Plugins\Import\Support\FrozenClock;

/**
 * The REST clients are driven through a fake HttpClientPort, so these tests
 * pin the REQUEST SHAPE — verb, URL, showMissing, token parameter, auth header.
 * They cannot say that Google answers those requests as documented; that is
 * stated as unverified in the README.
 */
final class GoogleGatewayTest extends TestCase
{
    private function client(FakeHttpClient $http, int $pageSize = 50, string $db = '(default)', string $emu = ''): FirestoreRestClient
    {
        return new FirestoreRestClient($http, new StaticAccessToken('SECRET-TOKEN'), 'my-proj', $db, $pageSize, 5, $emu);
    }

    public function test_list_documents_asks_for_missing_documents_and_pages_by_token(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json(['documents' => [['name' => 'x']], 'nextPageToken' => 'NEXT']));
        $page = $this->client($http)->listDocuments('users/u1/orders', 'TOK');

        $req = $http->requests[0];
        self::assertSame('GET', $req['method']);
        self::assertSame('https://firestore.googleapis.com/v1/projects/my-proj/databases/(default)/documents/users/u1/orders', $req['url']);
        self::assertSame('true', $req['options']['query']['showMissing'], 'without showMissing a parent-only path is invisible');
        self::assertSame('TOK', $req['options']['query']['pageToken']);
        self::assertSame(50, $req['options']['query']['pageSize']);
        self::assertArrayNotHasKey('offset', $req['options']['query']);
        self::assertSame('NEXT', $page['nextPageToken']);
    }

    public function test_the_first_page_sends_no_token_at_all(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json([]));
        $this->client($http)->listDocuments('users', null);

        self::assertArrayNotHasKey('pageToken', $http->requests[0]['options']['query']);
    }

    public function test_list_collection_ids_posts_to_the_documents_path_with_the_colon_verb(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json(['collectionIds' => ['orders', 'notes'], 'nextPageToken' => 'T']));
        $r    = $this->client($http)->listCollectionIds('users/u1', null);

        $req = $http->requests[0];
        self::assertSame('POST', $req['method']);
        self::assertSame('https://firestore.googleapis.com/v1/projects/my-proj/databases/(default)/documents/users/u1:listCollectionIds', $req['url']);
        self::assertSame(['pageSize' => 50], $req['options']['json']);
        self::assertSame(['orders', 'notes'], $r['ids']);
        self::assertSame('T', $r['nextPageToken']);
    }

    public function test_a_collection_id_page_token_is_forwarded_in_the_body(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json([]));
        $this->client($http)->listCollectionIds('users/u1', 'NEXT-COLLECTIONS');

        self::assertSame(['pageSize' => 50, 'pageToken' => 'NEXT-COLLECTIONS'], $http->requests[0]['options']['json']);
    }

    public function test_the_database_root_has_no_path_before_the_verb(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json([]));
        $this->client($http)->listCollectionIds('', null);

        self::assertStringEndsWith('/documents:listCollectionIds', $http->requests[0]['url']);
    }

    public function test_path_segments_are_encoded_but_slashes_between_them_are_not(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json([]));
        $this->client($http)->listDocuments('a b/c?d/e', null);

        self::assertStringEndsWith('/documents/a%20b/c%3Fd/e', $http->requests[0]['url']);
    }

    public function test_the_bearer_goes_in_a_header_and_nowhere_else(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json([]));
        $this->client($http)->listDocuments('users', null);

        $req = $http->requests[0];
        self::assertSame('Bearer SECRET-TOKEN', $req['options']['headers']['Authorization']);
        self::assertStringNotContainsString('SECRET-TOKEN', $req['url']);
        self::assertStringNotContainsString('SECRET-TOKEN', json_encode($req['options']['query'] ?? []));
    }

    public function test_the_emulator_is_addressed_over_http_without_a_real_host(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json([]));
        $this->client($http, emu: 'localhost:8080')->listDocuments('users', null);

        self::assertStringStartsWith('http://localhost:8080/v1/projects/my-proj/', $http->requests[0]['url']);
    }

    public function test_an_unauthorised_response_retries_once_with_a_fresh_token_then_gives_up(): void
    {
        $n    = 0;
        $http = new FakeHttpClient(function () use (&$n) {
            // A client that retried without a cap would never return; fail loudly instead.
            if (++$n > 3) {
                throw new \LogicException('the client is retrying a 401 without a limit');
            }

            return FakeHttpClient::json(['error' => ['status' => 'UNAUTHENTICATED', 'message' => 'expired']], 401);
        });

        try {
            $this->client($http)->listDocuments('users', null);
            self::fail('expected a GatewayException');
        } catch (GatewayException $e) {
            self::assertCount(2, $http->requests, 'one retry, not a loop');
            self::assertStringContainsString('401', $e->getMessage());
            self::assertStringContainsString('UNAUTHENTICATED', $e->getMessage());
        }
    }

    public function test_an_error_message_carries_googles_reason_and_never_the_token(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json(['error' => [
            'status'  => 'PERMISSION_DENIED',
            'message' => 'Missing or insufficient permissions: datastore.databases.list',
        ]], 403));

        try {
            $this->client($http)->listCollectionIds('', null);
            self::fail('expected a GatewayException');
        } catch (GatewayException $e) {
            self::assertStringContainsString('PERMISSION_DENIED', $e->getMessage());
            self::assertStringContainsString('datastore.databases.list', $e->getMessage());
            self::assertStringNotContainsString('SECRET-TOKEN', $e->getMessage() . json_encode($e->context));
        }
    }

    public function test_an_empty_listing_body_is_an_empty_page_not_an_error(): void
    {
        $http = new FakeHttpClient(fn () => new HttpClientResponse(200, '{}'));
        $r    = $this->client($http)->listDocuments('empty', null);

        self::assertSame(['documents' => [], 'nextPageToken' => null], $r);
    }

    public function test_page_size_is_bounded_where_the_server_would_silently_clamp_it(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->client(new FakeHttpClient(fn () => FakeHttpClient::json([])), 301);
    }

    public function test_describe_names_the_project_and_nothing_secret(): void
    {
        $d = $this->client(new FakeHttpClient(fn () => FakeHttpClient::json([])))->describe();

        self::assertSame('firestore project=my-proj database=(default)', $d);
    }

    // ── Firebase Auth ──────────────────────────────────────────────────────

    public function test_download_account_posts_the_token_and_returns_the_next_one(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json(['users' => [['localId' => 'u']], 'nextPageToken' => 'N']));
        $c    = new FirebaseAuthRestClient($http, new StaticAccessToken('T'), 'my-proj', 100, 5);

        $r = $c->downloadAccounts('P');

        $req = $http->requests[0];
        self::assertSame('POST', $req['method']);
        self::assertStringContainsString('/identitytoolkit/v3/relyingparty/downloadAccount', $req['url']);
        self::assertSame(['targetProjectId' => 'my-proj', 'maxResults' => 100, 'nextPageToken' => 'P'], $req['options']['json']);
        self::assertSame('N', $r['nextPageToken']);
    }

    public function test_hash_config_is_read_from_the_project_config(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json(['signIn' => ['hashConfig' => ['algorithm' => 'SCRYPT', 'rounds' => 8]]]));
        $c    = new FirebaseAuthRestClient($http, new StaticAccessToken('T'), 'my-proj');

        self::assertSame(['algorithm' => 'SCRYPT', 'rounds' => 8], $c->hashConfig());
        self::assertSame('https://identitytoolkit.googleapis.com/admin/v2/projects/my-proj/config', $http->requests[0]['url']);
    }

    public function test_the_firebase_auth_base_url_can_point_at_an_emulator_or_proxy(): void
    {
        $http = new FakeHttpClient(fn () => FakeHttpClient::json([]));
        $c    = new FirebaseAuthRestClient($http, new StaticAccessToken('T'), 'my-proj', 10, 5, 'http://127.0.0.1:9099');

        $c->hashConfig();
        $c->downloadAccounts(null);

        self::assertSame('http://127.0.0.1:9099/admin/v2/projects/my-proj/config', $http->requests[0]['url']);
        self::assertSame('http://127.0.0.1:9099/identitytoolkit/v3/relyingparty/downloadAccount', $http->requests[1]['url']);
    }

    // ── tokens ─────────────────────────────────────────────────────────────

    /** @return array{private: string, public: string} */
    private function keypair(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);

        return ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
    }

    public function test_the_service_account_assertion_is_a_valid_rs256_jwt(): void
    {
        $k    = $this->keypair();
        $json = json_encode(['client_email' => 'svc@p.iam.gserviceaccount.com', 'private_key' => $k['private']]);
        $tok  = ServiceAccountAccessToken::from($json, new FakeHttpClient(fn () => FakeHttpClient::json([])), new FrozenClock(1_800_000_000));

        $jwt = $tok->assertion(1_800_000_000);
        [$h, $c, $s] = explode('.', $jwt);

        $b64 = static fn (string $v): string => (string) base64_decode(strtr($v, '-_', '+/'));

        self::assertSame(1, openssl_verify($h . '.' . $c, $b64($s), $k['public'], \OPENSSL_ALGO_SHA256));
        self::assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode($b64($h), true));

        $claims = json_decode($b64($c), true);
        self::assertSame('svc@p.iam.gserviceaccount.com', $claims['iss']);
        self::assertSame(1_800_003_600, $claims['exp']);
        self::assertSame('https://oauth2.googleapis.com/token', $claims['aud']);
    }

    public function test_the_exchange_posts_a_form_and_caches_until_a_minute_before_expiry(): void
    {
        $k     = $this->keypair();
        $json  = json_encode(['client_email' => 'svc@p', 'private_key' => $k['private']]);
        $clock = new FrozenClock();
        $http  = new FakeHttpClient(fn () => FakeHttpClient::json(['access_token' => 'AT', 'expires_in' => 3600]));
        $tok   = ServiceAccountAccessToken::from($json, $http, $clock);

        self::assertSame('AT', $tok->token());
        self::assertSame('AT', $tok->token());
        self::assertCount(1, $http->requests, 'cached');
        self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $http->requests[0]['options']['form']['grant_type']);

        $clock->advance(3600 - 30);
        $tok->token();
        self::assertCount(2, $http->requests, 'refreshed inside the one-minute safety margin');
    }

    public function test_a_refused_exchange_does_not_echo_the_response_body(): void
    {
        $k    = $this->keypair();
        $json = json_encode(['client_email' => 'svc@p', 'private_key' => $k['private']]);
        $http = new FakeHttpClient(fn () => FakeHttpClient::json(['error' => 'invalid_grant', 'error_description' => 'assertion=LEAKED.JWT.PART'], 400));
        $tok  = ServiceAccountAccessToken::from($json, $http, new FrozenClock());

        try {
            $tok->token();
            self::fail('expected a GatewayException');
        } catch (GatewayException $e) {
            self::assertStringNotContainsString('LEAKED', $e->getMessage() . json_encode($e->context));
            self::assertStringContainsString('400', $e->getMessage());
        }
    }

    public function test_a_token_uri_that_is_not_https_is_refused(): void
    {
        $k = $this->keypair();

        $this->expectException(\InvalidArgumentException::class);
        ServiceAccountAccessToken::from(
            json_encode(['client_email' => 'a', 'private_key' => $k['private'], 'token_uri' => 'http://evil.example/token']),
            new FakeHttpClient(fn () => FakeHttpClient::json([])),
            new FrozenClock(),
        );
    }

    public function test_the_private_key_does_not_appear_in_a_debug_dump_or_an_error(): void
    {
        $k   = $this->keypair();
        $tok = ServiceAccountAccessToken::from(
            json_encode(['client_email' => 'svc@p', 'private_key' => $k['private']]),
            new FakeHttpClient(fn () => FakeHttpClient::json([])),
            new FrozenClock(),
        );

        ob_start();
        var_dump($tok);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString('BEGIN', $dump);
        self::assertStringNotContainsString(substr(trim(explode("\n", $k['private'])[1]), 0, 20), $dump);
    }

    public function test_a_garbage_key_fails_without_quoting_it(): void
    {
        $tok = ServiceAccountAccessToken::from(
            json_encode(['client_email' => 'svc@p', 'private_key' => 'not-a-key-SENSITIVE']),
            new FakeHttpClient(fn () => FakeHttpClient::json([])),
            new FrozenClock(),
        );

        try {
            $tok->assertion(1);
            self::fail('expected failure');
        } catch (\InvalidArgumentException $e) {
            self::assertStringNotContainsString('SENSITIVE', $e->getMessage());
        }
    }

    public function test_static_token_debug_output_is_redacted_and_empty_is_refused(): void
    {
        ob_start();
        var_dump(new StaticAccessToken('abc123secret'));
        self::assertStringNotContainsString('abc123secret', (string) ob_get_clean());

        $this->expectException(\InvalidArgumentException::class);
        new StaticAccessToken('');
    }
}
