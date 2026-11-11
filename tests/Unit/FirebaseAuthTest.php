<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Unit;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use PHPUnit\Framework\TestCase;
use Plugins\Import\Application\Credentials\FirebaseHashConfig;
use Plugins\Import\Application\Credentials\ForeignPasswordMapper;
use Plugins\Import\Application\Ports\FirebaseAuthReader;
use Plugins\Import\Domain\ImportedAccount;
use Plugins\Import\Domain\PasswordMaterial;
use Plugins\Import\Infrastructure\Sources\FirebaseAuthSource;

final class FirebaseAuthTest extends TestCase
{
    /** A project signer key and separator, as the console shows them: base64. */
    private const SIGNER    = 'jxspr8Ki0RYycVU8zykbdLGjFQ3McFUH0uiiTvC8pVMXAn210wjLNmdZJzxUECKbm0QsEmYUSDzZvpjeJ9WmXA==';
    private const SEPARATOR = 'Bw==';

    /**
     * @param list<array<string,mixed>>        $users
     * @param list<int>                        $pageSizes
     * @param array<string,mixed>|\Throwable   $hashConfig
     */
    private function reader(array $users, array $pageSizes = [1, 2], array|\Throwable $hashConfig = []): FirebaseAuthReader
    {
        return new class($users, $pageSizes, $hashConfig) implements FirebaseAuthReader {
            public function __construct(private array $users, private array $sizes, private array|\Throwable $config) {}

            public function hashConfig(): array
            {
                if ($this->config instanceof \Throwable) {
                    throw $this->config;
                }

                return $this->config;
            }

            public function downloadAccounts(?string $pageToken): array
            {
                $offset = $pageToken === null ? 0 : (int) explode(':', $pageToken)[0];
                $page   = $pageToken === null ? 0 : (int) explode(':', $pageToken)[1];
                $size   = $this->sizes[$page % count($this->sizes)];

                return [
                    'users'         => array_slice($this->users, $offset, $size),
                    'nextPageToken' => $offset + $size < count($this->users) ? ($offset + $size) . ':' . ($page + 1) : null,
                ];
            }

            public function project(): string
            {
                return 'proj';
            }

            public function describe(): string
            {
                return 'firebase-auth project=proj';
            }
        };
    }

    private function config(): array
    {
        return ['algorithm' => 'SCRYPT', 'signerKey' => self::SIGNER, 'saltSeparator' => self::SEPARATOR, 'rounds' => 8, 'memoryCost' => 8];
    }

    /** @return array{hash: string, salt: string} a real Firebase hash of $password, computed by the legacy plugin's own algorithm */
    private function hashOf(string $password): array
    {
        if (!class_exists(\Plugins\LegacyPasswords\Domain\Algorithms\FirebaseScrypt::class)) {
            self::markTestSkipped('the sibling hkm-plugin-legacy-passwords checkout is not available');
        }

        $salt   = base64_encode(random_bytes(16));
        $params = \Plugins\LegacyPasswords\Domain\FirebaseParameters::fromExport($salt, self::SEPARATOR, self::SIGNER, 8, 8);

        return ['hash' => (string) \Plugins\LegacyPasswords\Domain\Algorithms\FirebaseScrypt::recompute($password, $params), 'salt' => $salt];
    }

    /** @return list<ImportedAccount> */
    private function read(FirebaseAuthSource $s): array
    {
        return iterator_to_array($s->accounts(), false);
    }

    /** FAILURE MODE 3 for accounts: a short page with a token is not the end. */
    public function test_every_user_is_read_across_uneven_token_pages(): void
    {
        $users = [];

        for ($i = 1; $i <= 9; $i++) {
            $users[] = ['localId' => "u{$i}", 'email' => "u{$i}@x.test"];
        }

        foreach ([[1], [2, 1], [4, 1, 2], [9]] as $sizes) {
            self::assertCount(9, $this->read(new FirebaseAuthSource($this->reader($users, $sizes, $this->config()))), json_encode($sizes));
        }
    }

    public function test_the_hash_is_carried_with_its_salt_and_non_secret_parameters_only(): void
    {
        $h    = $this->hashOf('hunter2');
        $acct = $this->read(new FirebaseAuthSource($this->reader(
            [['localId' => 'u1', 'email' => 'a@x.test', 'passwordHash' => $h['hash'], 'salt' => $h['salt']]],
            [1],
            $this->config(),
        )))[0];

        self::assertSame('firebase-scrypt', $acct->password?->algorithm);
        self::assertSame($h['hash'], $acct->password?->hash);
        self::assertSame($h['salt'], $acct->password?->salt);
        self::assertSame(['mem_cost' => 8, 'rounds' => 8], $acct->password?->parameters);
    }

    public function test_the_project_secrets_are_not_in_the_material_the_debug_dump_or_the_description(): void
    {
        $h    = $this->hashOf('hunter2');
        $src  = new FirebaseAuthSource($this->reader(
            [['localId' => 'u1', 'passwordHash' => $h['hash'], 'salt' => $h['salt']]],
            [1],
            $this->config(),
        ));
        $acct = $this->read($src)[0];

        // What this plugin produces and holds. (The reader double above is the
        // TEST's, and naturally holds the config it was built with.)
        ob_start();
        var_dump($acct, FirebaseHashConfig::fromApi($this->config()));
        $everything = ob_get_clean() . json_encode($acct->password?->toArray()) . $src->describe() . $src->label() . $acct->password?->describe();

        self::assertStringNotContainsString(self::SIGNER, $everything);
        self::assertStringNotContainsString('jxspr8Ki0R', $everything);
    }

    public function test_a_real_reader_and_source_dump_holds_no_token_or_hash_config_secret(): void
    {
        $http   = new \Tests\Plugins\Import\Support\FakeHttpClient(static fn () => \Tests\Plugins\Import\Support\FakeHttpClient::json([]));
        $reader = new \Plugins\Import\Infrastructure\Gateways\FirebaseAuthRestClient(
            $http,
            new \Plugins\Import\Infrastructure\Gateways\StaticAccessToken('TOKEN-VALUE-123'),
            'proj',
        );
        $src = new FirebaseAuthSource($reader);

        ob_start();
        var_dump($src, $reader);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString('TOKEN-VALUE-123', $dump);
    }

    public function test_the_debug_dump_of_an_account_redacts_the_hash_and_salt(): void
    {
        $h    = $this->hashOf('hunter2');
        $acct = $this->read(new FirebaseAuthSource($this->reader(
            [['localId' => 'u1', 'email' => 'a@x.test', 'passwordHash' => $h['hash'], 'salt' => $h['salt']]],
            [1],
            $this->config(),
        )))[0];

        ob_start();
        var_dump($acct);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString($h['hash'], $dump);
        self::assertStringNotContainsString($h['salt'], $dump);
        self::assertStringNotContainsString('a@x.test', $dump);
    }

    public function test_url_safe_unpadded_base64_from_the_export_is_normalised(): void
    {
        $h = $this->hashOf('pw');
        $urlSafe = rtrim(strtr($h['hash'], '+/', '-_'), '=');

        $acct = $this->read(new FirebaseAuthSource($this->reader(
            [['localId' => 'u1', 'passwordHash' => $urlSafe, 'salt' => rtrim(strtr($h['salt'], '+/', '-_'), '=')]],
            [1],
            $this->config(),
        )))[0];

        self::assertSame($h['hash'], $acct->password?->hash);
        self::assertSame($h['salt'], $acct->password?->salt);
    }

    /**
     * THE POINT OF THE WHOLE PASSWORD DESIGN, end to end: import, store, read
     * back, rebuild a credential from the stored material plus the project's
     * own secrets, and verify the user's real password through password.legacy
     * — with no reset anywhere.
     */
    public function test_an_imported_firebase_hash_verifies_the_users_real_password_through_password_legacy(): void
    {
        $h    = $this->hashOf('correct horse');
        $acct = $this->read(new FirebaseAuthSource($this->reader(
            [['localId' => 'u1', 'passwordHash' => $h['hash'], 'salt' => $h['salt']]],
            [1],
            $this->config(),
        )))[0];

        // What the table holds, round-tripped through its array form.
        $stored   = $acct->password->toArray();
        $material = new PasswordMaterial($stored['algorithm'], $stored['hash'], $stored['salt'], $stored['parameters']);

        $legacy = new \Plugins\LegacyPasswords\Application\Services\LegacyPasswordService(
            config: \Plugins\LegacyPasswords\Infrastructure\Config\LegacyPasswordConfig::of(),
            hasher: null,
        );

        // The login path, as the README documents it. Secrets from the PROJECT, not the row.
        $params = \Plugins\LegacyPasswords\Domain\FirebaseParameters::fromExport(
            base64Salt:          (string) $material->salt,
            base64SaltSeparator: self::SEPARATOR,
            base64SignerKey:     self::SIGNER,
            memoryCost:          (int) $material->parameters['mem_cost'],
            rounds:              (int) $material->parameters['rounds'],
        );
        $credential = \Plugins\LegacyPasswords\Domain\LegacyCredential::firebaseScrypt($material->hash, $params);

        self::assertTrue($legacy->verify('correct horse', $credential)->verified, 'the right password verifies');
        self::assertFalse($legacy->verify('wrong horse', $credential)->verified, 'and a wrong one does not');
    }

    public function test_a_user_with_no_password_hash_is_an_account_without_a_password(): void
    {
        $acct = $this->read(new FirebaseAuthSource($this->reader(
            [['localId' => 'g1', 'email' => 'g@x.test', 'providerUserInfo' => [['providerId' => 'google.com']]]],
            [1],
            $this->config(),
        )))[0];

        self::assertNull($acct->password);
    }

    public function test_an_unusable_hash_config_stops_the_run_at_the_first_user_who_needs_it(): void
    {
        $src = new FirebaseAuthSource($this->reader(
            [
                ['localId' => 'google-only'],
                ['localId' => 'has-password', 'passwordHash' => 'AAAA', 'salt' => 'AAAA'],
            ],
            [10],
            ['algorithm' => 'BCRYPT'],
        ));

        $seen = [];

        try {
            foreach ($src->accounts() as $a) {
                $seen[] = $a->sourceId;
            }
            self::fail('expected a GatewayException');
        } catch (GatewayException $e) {
            self::assertSame(['google-only'], $seen, 'a passwordless account is fine; the one with a hash is not imported WITHOUT it');
            self::assertStringContainsString('BCRYPT', $e->getMessage());
            self::assertStringContainsString('Importing the account without its password is refused', $e->getMessage());
        }
    }

    public function test_a_hash_config_read_failure_does_not_block_a_project_with_no_passwords(): void
    {
        $src = new FirebaseAuthSource($this->reader(
            [['localId' => 'google-only']],
            [1],
            new GatewayException('403 on config', layer: 'x'),
        ));

        self::assertCount(1, $this->read($src));
    }

    public function test_a_corrupt_hash_or_salt_is_carried_verbatim_as_unrecognised(): void
    {
        $acct = $this->read(new FirebaseAuthSource($this->reader(
            [['localId' => 'u1', 'passwordHash' => '!!!not base64!!!', 'salt' => 'also bad']],
            [1],
            $this->config(),
        )))[0];

        self::assertSame(PasswordMaterial::UNRECOGNISED, $acct->password?->algorithm);
        self::assertSame('!!!not base64!!!', $acct->password?->hash);
        self::assertSame('also bad', $acct->password?->salt);
    }

    public function test_hash_config_refuses_other_algorithms_and_empty_secrets_by_name(): void
    {
        foreach ([
            ['algorithm' => 'BCRYPT'] + $this->config(),
            ['signerKey' => ''] + $this->config(),
            ['saltSeparator' => ''] + $this->config(),
            ['rounds' => 0] + $this->config(),
        ] as $bad) {
            try {
                FirebaseHashConfig::fromApi($bad);
                self::fail('expected a refusal for ' . json_encode(array_keys($bad)));
            } catch (\DomainException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_an_empty_signer_key_could_never_make_every_password_verify(): void
    {
        // The legacy plugin's own warning: an empty signer key hashes every password to
        // the same empty string. It must not even reach a row.
        $this->expectException(\DomainException::class);
        FirebaseHashConfig::fromApi(['signerKey' => ''] + $this->config());
    }

    public function test_created_at_milliseconds_become_an_utc_timestamp(): void
    {
        $acct = $this->read(new FirebaseAuthSource($this->reader([['localId' => 'u', 'createdAt' => '1700000000000']], [1], $this->config())))[0];

        self::assertSame('2023-11-14T22:13:20Z', $acct->createdAt);
    }

    public function test_a_user_without_a_local_id_is_an_error(): void
    {
        $this->expectException(GatewayException::class);
        $this->read(new FirebaseAuthSource($this->reader([['email' => 'x']], [1], $this->config())));
    }

    public function test_the_mapper_scrypt_bounds_agree_with_the_legacy_plugins_own(): void
    {
        if (!class_exists(\Plugins\LegacyPasswords\Domain\ScryptParameters::class)) {
            self::markTestSkipped('the sibling hkm-plugin-legacy-passwords checkout is not available');
        }

        foreach ([[0, 8], [1, 1], [14, 8], [20, 8], [24, 8], [30, 8], [31, 8], [14, 0], [14, 64], [14, 65], [20, 64]] as [$mem, $rounds]) {
            try {
                \Plugins\LegacyPasswords\Domain\FirebaseParameters::of('s', 'sep', 'key', $mem, $rounds);
                $theirs = true;
            } catch (\DomainException) {
                $theirs = false;
            }

            self::assertSame($theirs, ForeignPasswordMapper::scryptParametersAcceptable($mem, $rounds), "mem_cost={$mem} rounds={$rounds}");
        }
    }

    public function test_prefix_detection_agrees_with_the_legacy_plugins_detector(): void
    {
        if (!class_exists(\Plugins\LegacyPasswords\Domain\HashDetector::class)) {
            self::markTestSkipped('the sibling hkm-plugin-legacy-passwords checkout is not available');
        }

        $corpus = [
            '$2y$10$abc', '$2a$10$abc', '$2b$10$abc', '$2x$10$abc', '$2$10$abc', '$argon2id$v=19$m=1,t=1,p=1$a$b', '$argon2i$x',
            '$1$salt$hash', '$5$salt$hash', '$6$salt$hash', '$P$Babc', '$H$Babc', 'pbkdf2_sha256$1$s$h',
            md5('x'), 'plain', '', '$7$x', '$S$Dabc', '*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19', '$argon2d$v=19$m=1,t=1,p=1$a$b',
        ];

        foreach ($corpus as $hash) {
            self::assertSame(
                \Plugins\LegacyPasswords\Domain\HashDetector::algorithm($hash)?->value,
                ForeignPasswordMapper::algorithmOf($hash),
                'prefix detection drifted for ' . var_export($hash, true),
            );
        }
    }

    public function test_well_formedness_agrees_with_the_legacy_plugins_on_real_and_damaged_hashes(): void
    {
        if (!class_exists(\Plugins\LegacyPasswords\Domain\HashDetector::class)) {
            self::markTestSkipped('the sibling hkm-plugin-legacy-passwords checkout is not available');
        }

        $bcrypt = password_hash('x', \PASSWORD_BCRYPT, ['cost' => 4]);
        $corpus = [
            $bcrypt, substr($bcrypt, 0, 30), '$2y$12$abcdefghijklmnopqrstuv',
            password_hash('x', \PASSWORD_ARGON2ID), '$argon2id$', substr(password_hash('x', \PASSWORD_ARGON2ID), 0, 40),
            crypt('x', '$6$saltsalt$'), crypt('x', '$1$saltsalt$'), '$6$', '$6$salt$',
            '$P$Be.39vipNM3QIErUZ.CevixuseSbRo0', '$P$Be.39vipNM3QIErUZ.Cevix', '$H$9abcdefghijklmnopqrstuvwxyzABCD',
            'pbkdf2_sha256$600000$salt$' . base64_encode(random_bytes(32)), 'pbkdf2_sha256$600000$', 'pbkdf2_sha256$x$y$z',
        ];

        foreach ($corpus as $hash) {
            $algo = \Plugins\LegacyPasswords\Domain\HashDetector::algorithm($hash);

            if ($algo === null) {
                continue;
            }

            self::assertSame(
                \Plugins\LegacyPasswords\Domain\HashDetector::isWellFormed($hash, $algo),
                ForeignPasswordMapper::wellFormed($algo->value, $hash),
                'well-formedness drifted for ' . var_export($hash, true),
            );
        }
    }
}
