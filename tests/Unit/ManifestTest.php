<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Unit;

use PHPUnit\Framework\TestCase;
use Plugins\Import\API\Contracts\FirestoreInspectionContract;
use Plugins\Import\API\Contracts\ImportContract;
use Plugins\Import\Provider;

/** The manifest, the provider and the source tree must agree, or the boot fails somewhere nobody is looking. */
final class ManifestTest extends TestCase
{
    private string $root;

    /** @var array<string,mixed> */
    private array $module;

    protected function setUp(): void
    {
        $this->root   = \dirname(__DIR__, 2);
        $this->module = json_decode((string) file_get_contents($this->root . '/module.json'), true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private function phpFiles(string ...$dirs): array
    {
        $out = [];

        foreach ($dirs as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));

            foreach ($it as $f) {
                if ($f->getExtension() === 'php') {
                    $out[] = $f->getPathname();
                }
            }
        }

        return $out;
    }

    public function test_the_provider_mirrors_the_manifest(): void
    {
        $p = new Provider();

        self::assertSame($this->module['solves'], $p->solves());
        self::assertSame($this->module['requires'], $p->requires());
        self::assertSame($this->module['exposes'], $p->exposes());
        self::assertSame([ImportContract::class, FirestoreInspectionContract::class], $p->exposes());
    }

    public function test_the_kernel_constraint_is_declared_and_there_are_no_routes(): void
    {
        self::assertMatchesRegularExpression('/^\^\d+\.\d+/', $this->module['kernel']);
        self::assertSame([], $this->module['routes']);
        self::assertArrayNotHasKey('groups', $this->module);
        self::assertArrayNotHasKey('routePrefix', $this->module);
    }

    public function test_every_env_var_the_code_reads_is_declared_and_every_declaration_is_read(): void
    {
        $read = [];

        foreach ($this->phpFiles('API', 'Application', 'Domain', 'Infrastructure') as $file) {
            preg_match_all("/\benv\(\s*'([A-Z0-9_]+)'/", (string) file_get_contents($file), $m);
            array_push($read, ...$m[1]);
        }

        $declared = array_map(static fn ($c): string => \is_array($c) ? $c['key'] : $c, $this->module['config']);

        sort($read);
        sort($declared);

        self::assertSame(array_values(array_unique($read)), $declared);
    }

    public function test_secrets_have_no_default_and_are_optional_so_enable_writes_them_commented_out(): void
    {
        $byKey = [];

        foreach ($this->module['config'] as $c) {
            $byKey[$c['key']] = $c;
        }

        foreach (['IMPORT_FIRESTORE_CREDENTIALS', 'IMPORT_FIRESTORE_ACCESS_TOKEN', 'IMPORT_SUPABASE_PASSWORD'] as $secret) {
            self::assertFalse($byKey[$secret]['required']);
            self::assertArrayNotHasKey('default', $byKey[$secret], "{$secret} must not ship a default value");
        }
    }

    public function test_no_getenv_and_no_raw_curl_anywhere_in_production_code(): void
    {
        foreach ($this->phpFiles('API', 'Application', 'Domain', 'Infrastructure') as $file) {
            $code = (string) file_get_contents($file);
            $code = (string) preg_replace('#/\*.*?\*/#s', '', $code);   // docblocks may SAY getenv

            self::assertDoesNotMatchRegularExpression('/\bgetenv\s*\(/', $code, $file);
            self::assertDoesNotMatchRegularExpression('/\bcurl_(init|exec|setopt)\s*\(/', $code, $file);
            self::assertDoesNotMatchRegularExpression('/\b(?:file_get_contents|fopen)\s*\(\s*[\'"]https?:/', $code, $file);
        }
    }

    public function test_the_domain_layer_imports_nothing_outside_the_domain(): void
    {
        $violations = [];
        $files      = $this->phpFiles('Domain');

        foreach ($files as $file) {
            preg_match_all('/^use\s+([^;]+);/m', (string) file_get_contents($file), $m);

            foreach ($m[1] as $import) {
                if (!str_starts_with($import, 'Plugins\\Import\\Domain\\')) {
                    $violations[] = basename($file) . ' imports ' . $import;
                }
            }
        }

        self::assertNotEmpty($files);
        self::assertSame([], $violations);
    }

    public function test_the_application_layer_imports_no_infrastructure(): void
    {
        foreach ($this->phpFiles('Application') as $file) {
            self::assertStringNotContainsString('Plugins\\Import\\Infrastructure', (string) file_get_contents($file), basename($file));
        }
    }

    public function test_the_domain_and_application_layers_do_not_import_the_legacy_passwords_plugin(): void
    {
        foreach ($this->phpFiles('Domain', 'Application', 'Infrastructure', 'API') as $file) {
            preg_match_all('/^use\s+([^;]+);/m', (string) file_get_contents($file), $m);

            foreach ($m[1] as $import) {
                self::assertStringStartsNotWith('Plugins\\LegacyPasswords\\', $import, basename($file));
            }
        }
    }

    public function test_every_message_key_the_commands_use_exists_in_both_languages(): void
    {
        $en = require $this->root . '/resources/lang/en/cli.php';
        $fr = require $this->root . '/resources/lang/fr/cli.php';

        self::assertSame(array_keys($en), array_keys($fr), 'en and fr must carry exactly the same keys');

        foreach ($this->phpFiles('Infrastructure/Cli') as $file) {
            preg_match_all("/->get\(\s*'([a-z_.]+)'/", (string) file_get_contents($file), $m);

            foreach ($m[1] as $key) {
                self::assertArrayHasKey($key, $en, "{$key} used in " . basename($file));
            }
        }

        foreach ($en as $key => $line) {
            preg_match_all('/:([a-z]+)/', $line, $en_ph);
            preg_match_all('/:([a-z]+)/', $fr[$key], $fr_ph);
            $a = array_unique($en_ph[1]);
            $b = array_unique($fr_ph[1]);
            sort($a);
            sort($b);
            self::assertSame($a, $b, "placeholders of {$key} differ between en and fr");
        }
    }

    public function test_the_commands_in_the_manifest_exist_and_are_registered_by_the_provider(): void
    {
        $provider = (string) file_get_contents($this->root . '/Provider.php');

        foreach ($this->module['commands'] as $class) {
            self::assertTrue(class_exists($class), $class);
            self::assertStringContainsString(substr($class, strrpos($class, '\\') + 1), $provider);
        }
    }

    public function test_the_migration_declares_a_down_that_drops_what_up_creates(): void
    {
        $code = (string) file_get_contents($this->root . '/database/migrations/2026_11_11_000001_create_import_accounts_table.php');

        self::assertStringContainsString("create('import_accounts'", $code);
        self::assertStringContainsString("dropIfExists('import_accounts')", $code);
    }

    public function test_the_changelog_and_readme_exist_and_carry_no_tool_attribution(): void
    {
        foreach (['README.md', 'CHANGELOG.md'] as $doc) {
            $text = (string) file_get_contents($this->root . '/' . $doc);

            self::assertNotSame('', $text, $doc);
            self::assertDoesNotMatchRegularExpression('/co-authored-by|generated (with|by)|claude/i', $text, $doc);
        }
    }
}
