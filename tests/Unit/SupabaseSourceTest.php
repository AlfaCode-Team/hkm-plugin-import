<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Unit;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use PHPUnit\Framework\TestCase;
use Plugins\Import\Application\Credentials\ForeignPasswordMapper;
use Plugins\Import\Domain\ImportRecord;
use Plugins\Import\Domain\PasswordMaterial;
use Plugins\Import\Infrastructure\Sources\SupabaseAuthSource;
use Plugins\Import\Infrastructure\Sources\SupabaseSource;
use Tests\Plugins\Import\Support\FakeSupabase;
use Tests\Plugins\Import\Support\FrozenClock;

final class SupabaseSourceTest extends TestCase
{
    /** @return array<string,mixed> */
    private function tables(): array
    {
        $rows = [];

        for ($i = 1; $i <= 7; $i++) {
            $rows[] = ['id' => sprintf('%02d', $i), 'title' => "t{$i}", 'qty' => $i, 'price' => '9.90', 'meta' => '{"k":' . $i . '}', 'ok' => true, 'at' => '2024-01-02 03:04:05+00', 'tags' => '{a,b}'];
        }

        return ['public.items' => [
            'columns' => [
                ['name' => 'id', 'type' => 'text', 'nullable' => false],
                ['name' => 'title', 'type' => 'text', 'nullable' => true],
                ['name' => 'qty', 'type' => 'integer', 'nullable' => false],
                ['name' => 'price', 'type' => 'numeric', 'nullable' => false],
                ['name' => 'meta', 'type' => 'jsonb', 'nullable' => true],
                ['name' => 'ok', 'type' => 'boolean', 'nullable' => false],
                ['name' => 'at', 'type' => 'timestamp with time zone', 'nullable' => true],
                ['name' => 'tags', 'type' => 'ARRAY', 'nullable' => true],
            ],
            'pk'   => ['id'],
            'rows' => $rows,
        ]];
    }

    /** @return list<ImportRecord> */
    private function read(FakeSupabase $fake, int $pageSize = 3): array
    {
        return iterator_to_array((new SupabaseSource($fake, ['items'], pageSize: $pageSize))->records(), false);
    }

    public function test_every_row_is_read_across_uneven_keyset_pages(): void
    {
        foreach ([[1], [2, 1], [5], [1, 3, 2]] as $sizes) {
            $recs = $this->read(new FakeSupabase($this->tables(), $sizes));

            self::assertCount(7, $recs, json_encode($sizes));
        }
    }

    public function test_pages_are_keyset_pages_and_there_is_no_offset_anywhere(): void
    {
        $fake = new FakeSupabase($this->tables(), [2]);
        $this->read($fake);

        // after = the previous page's LAST KEY, never a count.
        self::assertSame([null, '02', '04', '06', '07'], array_column($fake->calls, 2));

        // The interface has no offset parameter to misuse.
        $params = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod(\Plugins\Import\Application\Ports\SupabaseReader::class, 'after'))->getParameters(),
        );
        self::assertSame(['schema', 'table', 'keyColumn', 'after', 'limit'], $params);
    }

    public function test_the_listing_ends_on_an_empty_page_not_a_short_one(): void
    {
        $fake = new FakeSupabase($this->tables(), [3]);
        $this->read($fake, 10);

        // 7 rows, served 3 at a time though 10 were asked for: pages of 3, 3, 1, then the empty one.
        self::assertCount(4, $fake->calls, 'a page shorter than the limit was NOT taken as the end');
    }

    public function test_values_are_coerced_to_the_types_the_catalogue_declares(): void
    {
        $r = $this->read(new FakeSupabase($this->tables()))[0];

        self::assertSame('01', $r->path->id());
        self::assertSame(1, $r->fields['qty']);
        self::assertSame('9.90', $r->fields['price'], 'numeric stays an exact decimal string');
        self::assertSame(['k' => 1], $r->fields['meta']);
        self::assertTrue($r->fields['ok']);
        self::assertInstanceOf(\DateTimeImmutable::class, $r->fields['at']);
        self::assertArrayNotHasKey('id', $r->fields, 'the key is the id, not a field');
    }

    public function test_a_column_with_no_faithful_mapping_is_carried_raw_and_listed(): void
    {
        $src = new SupabaseSource(new FakeSupabase($this->tables()), ['items']);

        self::assertSame(['tags'], $src->rawColumns('items'));
        self::assertSame('{a,b}', iterator_to_array($src->records(), false)[0]->fields['tags']);
    }

    public function test_a_value_that_contradicts_the_catalogue_fails_its_row(): void
    {
        $t = $this->tables();
        $t['public.items']['rows'][2]['qty'] = 'lots';

        $recs = $this->read(new FakeSupabase($t));

        self::assertNotNull($recs[2]->problem);
        self::assertNull($recs[1]->problem);
        self::assertNull($recs[3]->problem);
    }

    public function test_bytea_is_refused_per_row_not_corrupted(): void
    {
        $t = $this->tables();
        $t['public.items']['columns'][] = ['name' => 'blob', 'type' => 'bytea', 'nullable' => true];
        $t['public.items']['rows'][0]['blob'] = fopen('php://memory', 'rb');

        $recs = $this->read(new FakeSupabase($t));

        self::assertStringContainsString('bytea', (string) $recs[0]->problem);
        self::assertNull($recs[1]->problem);
    }

    public function test_a_composite_or_missing_primary_key_is_refused_by_name(): void
    {
        foreach ([[], ['a', 'b']] as $pk) {
            $t = $this->tables();
            $t['public.items']['pk'] = $pk;

            try {
                $this->read(new FakeSupabase($t));
                self::fail('expected a refusal');
            } catch (GatewayException $e) {
                self::assertStringContainsString('OFFSET', $e->getMessage());
            }
        }
    }

    public function test_a_missing_table_is_an_error_not_an_empty_import(): void
    {
        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('does not exist');

        iterator_to_array((new SupabaseSource(new FakeSupabase([]), ['nope']))->records());
    }

    public function test_a_cursor_that_does_not_advance_stops_instead_of_looping(): void
    {
        $reader = new class implements \Plugins\Import\Application\Ports\SupabaseReader {
            public function columns(string $s, string $t): array
            {
                return [['name' => 'id', 'type' => 'text', 'nullable' => false]];
            }

            public function primaryKey(string $s, string $t): array
            {
                return ['id'];
            }

            public function after(string $s, string $t, string $k, ?string $after, int $limit): array
            {
                return [['id' => 'same']]; // ignores the cursor
            }

            public function identity(): string
            {
                return 'stuck/db';
            }

            public function describe(): string
            {
                return 'stuck';
            }
        };

        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('did not advance');

        iterator_to_array((new SupabaseSource($reader, ['t']))->records());
    }

    public function test_naming_no_tables_is_refused_there_is_no_all_tables_mode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SupabaseSource(new FakeSupabase([]), []);
    }

    // ── auth.users ─────────────────────────────────────────────────────────

    private function authRows(): FakeSupabase
    {
        $bcrypt = password_hash('pw', \PASSWORD_BCRYPT, ['cost' => 4]);

        return new FakeSupabase(['auth.users' => [
            'columns' => [],
            'pk'      => ['id'],
            'rows'    => [
                ['id' => 'a', 'email' => 'a@x.test', 'encrypted_password' => $bcrypt, 'email_confirmed_at' => '2024-01-01', 'raw_user_meta_data' => '{"full_name":"Ada L"}', 'banned_until' => null, 'deleted_at' => null, 'phone' => '', 'created_at' => '2024-01-01'],
                ['id' => 'b', 'email' => 'b@x.test', 'encrypted_password' => '', 'email_confirmed_at' => null, 'raw_user_meta_data' => null, 'banned_until' => null, 'deleted_at' => null, 'phone' => '+25570000000', 'created_at' => '2024-01-01'],
                ['id' => 'c', 'email' => 'c@x.test', 'encrypted_password' => '$2y$10$tooshort', 'email_confirmed_at' => null, 'raw_user_meta_data' => '{}', 'banned_until' => '2099-01-01T00:00:00Z', 'deleted_at' => null, 'phone' => null, 'created_at' => null],
                ['id' => 'd', 'email' => 'd@x.test', 'encrypted_password' => md5('x'), 'email_confirmed_at' => null, 'raw_user_meta_data' => '{}', 'banned_until' => '2000-01-01T00:00:00Z', 'deleted_at' => '2024-02-02', 'phone' => null, 'created_at' => null],
            ],
        ]]);
    }

    /** @return array<string, \Plugins\Import\Domain\ImportedAccount> */
    private function accounts(): array
    {
        $out = [];

        foreach ((new SupabaseAuthSource($this->authRows(), new FrozenClock(1_800_000_000), pageSize: 2))->accounts() as $a) {
            $out[$a->sourceId] = $a;
        }

        return $out;
    }

    public function test_accounts_from_different_databases_get_different_source_labels(): void
    {
        $src = new SupabaseAuthSource($this->authRows(), new FrozenClock(), pageSize: 2);

        self::assertSame('supabase:fake/db', $src->label());
    }

    public function test_the_bcrypt_hash_is_carried_exactly_as_written(): void
    {
        $a = $this->accounts()['a'];

        self::assertSame('bcrypt', $a->password?->algorithm);
        self::assertTrue(password_verify('pw', (string) $a->password?->hash), 'the carried hash is the original, untouched');
        self::assertSame('Ada L', $a->displayName);
        self::assertTrue($a->emailVerified);
    }

    public function test_an_account_with_no_password_is_reported_as_having_none_not_as_having_a_bad_one(): void
    {
        $b = $this->accounts()['b'];

        self::assertNull($b->password);
        self::assertSame('+25570000000', $b->phone);
    }

    public function test_a_truncated_or_unknown_hash_is_carried_verbatim_as_unrecognised(): void
    {
        $accounts = $this->accounts();

        self::assertSame(PasswordMaterial::UNRECOGNISED, $accounts['c']->password?->algorithm);
        self::assertSame('$2y$10$tooshort', $accounts['c']->password?->hash, 'nothing is thrown away on the importer\'s say-so');
        self::assertSame(PasswordMaterial::UNRECOGNISED, $accounts['d']->password?->algorithm);
        self::assertSame(md5('x'), $accounts['d']->password?->hash, 'a bare digest is not guessed at');
    }

    public function test_bans_and_soft_deletes_become_disabled_rather_than_vanishing(): void
    {
        $accounts = $this->accounts();

        self::assertTrue($accounts['c']->disabled, 'banned until 2099');
        self::assertTrue($accounts['d']->disabled, 'soft-deleted, although its ban has expired');
        self::assertFalse($accounts['a']->disabled);
        self::assertCount(4, $accounts, 'nothing was dropped');
    }

    public function test_the_mapper_recognises_the_five_self_describing_families(): void
    {
        $m = new ForeignPasswordMapper();

        $cases = [
            'bcrypt'  => password_hash('x', \PASSWORD_BCRYPT, ['cost' => 4]),
            'phpass'  => '$P$Be.39vipNM3QIErUZ.CevixuseSbRo0',
            'crypt'   => crypt('x', '$6$saltsalt$'),
            'pbkdf2'  => 'pbkdf2_sha256$600000$salt$' . base64_encode(random_bytes(32)),
            'argon2'  => password_hash('x', \PASSWORD_ARGON2ID),
        ];

        foreach ($cases as $algorithm => $hash) {
            self::assertSame($algorithm, $m->fromStored($hash)->algorithm, $algorithm);
        }
    }
}
