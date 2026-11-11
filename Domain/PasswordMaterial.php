<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/**
 * What it takes to verify a foreign password later — and NOTHING that
 * would let a reader of the destination do so without the project's secrets.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * PRESERVED, NEVER RESET
 * ════════════════════════════════════════════════════════════════════════════
 *
 * An imported account keeps the hash its old system wrote. The password.legacy
 * plugin verifies it at the user's next login and upgrades it in the same
 * request (the only moment the plaintext exists). Resetting instead — mailing
 * every user a link, or marking every account "must change password" — turns a
 * migration into an incident and loses everyone who never answers the email.
 *
 * `$algorithm` is a LegacyAlgorithm value, plus the one this plugin adds:
 * `unrecognised`, for a stored string no scheme claims. That one is still
 * CARRIED, verbatim, so nothing is thrown away on the importer's say-so; it is
 * counted and reported, and nobody can log in with it until someone decides
 * what it is.
 *
 * `$parameters` holds the NON-SECRET scheme parameters (cost factors, rounds).
 * A secret that is the same for the whole project — Firebase's signer key and
 * salt separator — is never written here: it would put the key in every row
 * of a table, in every backup of it. Those stay in the project's own secret
 * store and are supplied again when a credential is rebuilt, through
 * `Application\Credentials\ForeignPasswordMapper`.
 */
final readonly class PasswordMaterial
{
    public const UNRECOGNISED = 'unrecognised';

    /** @param array<string,scalar> $parameters */
    public function __construct(
        public string $algorithm,
        public string $hash,
        public ?string $salt = null,
        public array $parameters = [],
    ) {}

    public function recognised(): bool
    {
        return $this->algorithm !== self::UNRECOGNISED;
    }

    /** @return array{algorithm:string, hash:string, salt:?string, parameters:array<string,scalar>} */
    public function toArray(): array
    {
        return [
            'algorithm'  => $this->algorithm,
            'hash'       => $this->hash,
            'salt'       => $this->salt,
            'parameters' => $this->parameters,
        ];
    }

    /** Safe to print: no hash, no salt. */
    public function describe(): string
    {
        return $this->algorithm . '/' . \strlen($this->hash) . 'ch';
    }

    public function __debugInfo(): array
    {
        return [
            'algorithm'  => $this->algorithm,
            'hash'       => '[redacted: ' . \strlen($this->hash) . ' characters]',
            'salt'       => $this->salt === null ? null : '[redacted]',
            'parameters' => $this->parameters,
        ];
    }
}
