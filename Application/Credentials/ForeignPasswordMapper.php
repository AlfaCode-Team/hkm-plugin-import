<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Credentials;

use Plugins\Import\Domain\PasswordMaterial;

/**
 * Foreign hash IN, {@see PasswordMaterial} out: the shape the
 * `password.legacy` plugin's credentials are built from at login.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * PRESERVE, DO NOT RESET
 * ════════════════════════════════════════════════════════════════════════════
 *
 * Nothing in this plugin invalidates a password, sets a "must reset" flag, or
 * mints a reset token. Every hash goes across as written; verification happens
 * later, during the user's own login, where `LegacyVerdict::mustUpgrade()` has
 * the application replace it with its own scheme.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * Why this does not import from password.legacy
 * ────────────────────────────────────────────────────────────────────────────
 * Its published surface is `LegacyPasswordContract`, whose `verify()` takes a
 * `LegacyCredential`. That class lives in its Domain layer and is not in its
 * `exposes[]`, so no other plugin may import it — the access rules (and
 * `ground check`) refuse. The import path never needs to VERIFY anything, only
 * to hand over what a credential is built from, so this class produces plain
 * data whose fields are the named constructors' parameters one for one:
 *
 *   bcrypt / argon2 / crypt / phpass / pbkdf2  →  LegacyCredential::<name>($hash)
 *   firebase-scrypt  →  LegacyCredential::firebaseScrypt($hash,
 *                          FirebaseParameters::fromExport(
 *                              base64Salt: $material->salt,
 *                              base64SaltSeparator: <project secret>,
 *                              base64SignerKey:     <project secret>,
 *                              memoryCost: $material->parameters['mem_cost'],
 *                              rounds:     $material->parameters['rounds']))
 *
 * Whether that mapping stays true is checked by a test that rebuilds real
 * credentials from imported material and verifies a known password through the
 * legacy plugin's own service — not by this class trusting its own reading of it.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * The failure that cannot be allowed to be quiet
 * ────────────────────────────────────────────────────────────────────────────
 * A hash that is corrupt, truncated or unrecognised is still CARRIED, verbatim,
 * with the algorithm `unrecognised` — never dropped and never replaced with a
 * blank. The report counts them. The alternative, an account that imports
 * "successfully" with a password that silently verifies nothing, is the exact
 * migration failure the password.legacy README opens with.
 */
final class ForeignPasswordMapper
{
    /** Prefix → algorithm, the five self-describing families. */
    private const PREFIXES = [
        '$2y$'      => 'bcrypt',
        '$2a$'      => 'bcrypt',
        '$2b$'      => 'bcrypt',
        '$2x$'      => 'bcrypt',
        '$2$'       => 'bcrypt',
        '$argon2'   => 'argon2',
        '$1$'       => 'crypt',
        '$5$'       => 'crypt',
        '$6$'       => 'crypt',
        '$P$'       => 'phpass',
        '$H$'       => 'phpass',
        'pbkdf2_'   => 'pbkdf2',
    ];

    /** Firebase's scrypt parameter bounds, as the legacy plugin enforces them. */
    public const MAX_MEMORY_COST = 30;
    public const MAX_BLOCK_SIZE  = 64;
    public const MAX_MEMORY_BYTES = 256 * 1024 * 1024;

    /** A self-describing hash (Supabase's bcrypt, a WordPress phpass, …). */
    public function fromStored(string $stored): PasswordMaterial
    {
        $algorithm = self::algorithmOf($stored);

        if ($algorithm === null || !self::wellFormed($algorithm, $stored)) {
            // Carried verbatim; the report counts it. See the class docblock.
            return new PasswordMaterial(PasswordMaterial::UNRECOGNISED, $stored);
        }

        return new PasswordMaterial($algorithm, $stored);
    }

    /**
     * Firebase's modified scrypt: the user's `passwordHash` and `salt`, plus the
     * project's {@see FirebaseHashConfig}.
     *
     * The project secrets (signer key, salt separator) are validated and then
     * DISCARDED — they are not in the returned material, so they cannot end up
     * in a table.
     */
    public function fromFirebase(string $passwordHash, string $salt, FirebaseHashConfig $config): PasswordMaterial
    {
        $hash = self::standardBase64($passwordHash);
        $salt64 = self::standardBase64($salt);

        if (
            $hash === null
            || $salt64 === null
            || self::standardBase64($config->signerKey) === null
            || self::standardBase64($config->saltSeparator) === null
            || !self::scryptParametersAcceptable($config->memoryCost, $config->rounds)
        ) {
            return new PasswordMaterial(PasswordMaterial::UNRECOGNISED, $passwordHash, $salt);
        }

        return new PasswordMaterial(
            'firebase-scrypt',
            $hash,
            $salt64,
            ['mem_cost' => $config->memoryCost, 'rounds' => $config->rounds],
        );
    }

    public static function algorithmOf(string $stored): ?string
    {
        foreach (self::PREFIXES as $prefix => $algorithm) {
            if (str_starts_with($stored, $prefix)) {
                return $algorithm;
            }
        }

        return null;
    }

    /**
     * Does the string have the SHAPE of its own scheme? A `$2y$` prefix over a
     * column truncated at 30 characters is a corrupt hash, not a bcrypt one, and
     * it would fail for every row of that shape at login.
     */
    public static function wellFormed(string $algorithm, string $stored): bool
    {
        return match ($algorithm) {
            'bcrypt' => password_get_info($stored)['algo'] !== null,
            'argon2' => preg_match('/^\$argon2(?:i|id)\$v=\d+\$m=\d+,t=\d+,p=\d+\$[A-Za-z0-9+\/]+\$[A-Za-z0-9+\/]+$/', $stored) === 1,
            'crypt'  => preg_match('/^\$[156]\$(?:rounds=\d+\$)?[^$]{1,16}\$[.\/A-Za-z0-9]{8,}$/', $stored) === 1,
            'phpass' => preg_match('/^\$[PH]\$[.\/0-9A-Za-z]{31}$/', $stored) === 1,
            'pbkdf2' => preg_match('/^pbkdf2_[a-z0-9]+\$\d+\$[^$]+\$[A-Za-z0-9+\/=]+$/', $stored) === 1,
            default  => false,
        };
    }

    /** N = 2^memoryCost, r = rounds: refuse what could not be verified within the legacy plugin's own ceilings. */
    public static function scryptParametersAcceptable(int $memoryCost, int $rounds): bool
    {
        if ($memoryCost < 1 || $memoryCost > self::MAX_MEMORY_COST || $rounds < 1 || $rounds > self::MAX_BLOCK_SIZE) {
            return false;
        }

        return 128 * (1 << $memoryCost) * $rounds <= self::MAX_MEMORY_BYTES;
    }

    /**
     * Firebase exports are base64 in the URL-SAFE alphabet (`-` `_`, often
     * unpadded). The password.legacy plugin compares against standard, padded
     * base64, so a value is normalised once, here, rather than failing to match
     * for every user. Returns null for anything that is not base64 at all.
     */
    public static function standardBase64(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9+\/_-]+={0,2}$/', $value) !== 1) {
            return null;
        }

        $std = strtr(rtrim($value, '='), '-_', '+/');
        $std .= str_repeat('=', (4 - \strlen($std) % 4) % 4);

        $raw = base64_decode($std, true);

        return $raw === false || $raw === '' ? null : $std;
    }
}
