<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * Import — `import_accounts`: a STAGING table for login accounts read from an
 * identity source (Firebase Auth, Supabase auth.users).
 *
 * It is deliberately not the application's users table. This plugin has no
 * business knowing that schema; it lands every account, with its password
 * material, here, and the application's own user module adopts rows from it.
 *
 * The primary key is (source, source_id), NOT a concatenation of the two — a
 * joined string is ambiguous the moment a source id contains the separator,
 * and two accounts sharing a key is the merge this plugin exists to prevent.
 *
 * `password_hash` / `password_salt` are the FOREIGN hash exactly as the old
 * system wrote it, carried so password.legacy can verify it at the user's next
 * login. Project-wide secrets (Firebase's signer key) are never written here.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('import_accounts', static function ($t) {
            $t->string('source', 128);
            $t->string('source_id', 255);
            $t->string('email', 320)->nullable();
            $t->string('display_name', 255)->nullable();
            $t->string('phone', 64)->nullable();
            $t->boolean('email_verified')->default(false);
            $t->boolean('disabled')->default(false);
            $t->string('password_algorithm', 32)->nullable();
            $t->text('password_hash')->nullable();
            $t->text('password_salt')->nullable();
            $t->text('password_parameters')->nullable();
            $t->string('source_created_at', 40)->nullable();
            $t->timestamp('imported_at')->nullable();

            $t->primary(['source', 'source_id'], 'pk_import_accounts');
            $t->index(['email'], 'idx_import_accounts_email');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('import_accounts');
    }
};
