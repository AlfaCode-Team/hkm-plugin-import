<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Config;

/**
 * Every environment variable this plugin reads, in one place, each declared in
 * module.json `config[]`.
 *
 * Source credentials live HERE and only here: nothing takes them as a command
 * line argument, because an argument is visible to every process on the machine
 * through `ps` and lands in the shell history.
 */
final readonly class ImportConfig
{
    public function __construct(
        public int $batchSize = 100,
        public int $maxPages = 1_000_000,
        public int $ledgerMax = 5_000_000,
        public int $jsonMaxBytes = 268_435_456,
        public string $firestoreProject = '',
        public string $firestoreDatabase = '(default)',
        #[\SensitiveParameter] public string $firestoreCredentials = '',
        #[\SensitiveParameter] public string $firestoreAccessToken = '',
        public string $firestoreEmulator = '',
        public int $timeout = 30,
        public string $firebaseAuthBaseUrl = 'https://identitytoolkit.googleapis.com',
        public string $supabaseDsn = '',
        public string $supabaseUser = '',
        #[\SensitiveParameter] public string $supabasePassword = '',
        public string $supabaseSchema = 'public',
    ) {}

    public static function fromEnv(): self
    {
        return new self(
            batchSize:             max(1, (int) env('IMPORT_BATCH_SIZE', 100)),
            maxPages:              max(1, (int) env('IMPORT_MAX_PAGES', 1_000_000)),
            ledgerMax:             max(1, (int) env('IMPORT_LEDGER_MAX', 5_000_000)),
            jsonMaxBytes:          max(1, (int) env('IMPORT_JSON_MAX_BYTES', 268_435_456)),
            firestoreProject:      trim((string) env('IMPORT_FIRESTORE_PROJECT_ID', '')),
            firestoreDatabase:     trim((string) env('IMPORT_FIRESTORE_DATABASE', '(default)')) ?: '(default)',
            firestoreCredentials:  (string) env('IMPORT_FIRESTORE_CREDENTIALS', ''),
            firestoreAccessToken:  trim((string) env('IMPORT_FIRESTORE_ACCESS_TOKEN', '')),
            firestoreEmulator:     trim((string) env('IMPORT_FIRESTORE_EMULATOR_HOST', '')),
            timeout:               max(1, (int) env('IMPORT_TIMEOUT', 30)),
            firebaseAuthBaseUrl:   rtrim(trim((string) env('IMPORT_FIREBASE_AUTH_BASE_URL', 'https://identitytoolkit.googleapis.com')), '/') ?: 'https://identitytoolkit.googleapis.com',
            supabaseDsn:           trim((string) env('IMPORT_SUPABASE_DSN', '')),
            supabaseUser:          (string) env('IMPORT_SUPABASE_USER', ''),
            supabasePassword:      (string) env('IMPORT_SUPABASE_PASSWORD', ''),
            supabaseSchema:        trim((string) env('IMPORT_SUPABASE_SCHEMA', 'public')) ?: 'public',
        );
    }

    /** Which sources are configured — names only, never a value. */
    public function describe(): string
    {
        return \sprintf(
            'firestore=%s supabase=%s batch=%d',
            $this->firestoreProject !== '' ? 'configured' : 'not configured',
            $this->supabaseDsn !== '' ? 'configured' : 'not configured',
            $this->batchSize,
        );
    }

    public function __debugInfo(): array
    {
        return ['config' => $this->describe()];
    }
}
