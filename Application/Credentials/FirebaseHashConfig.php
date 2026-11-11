<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Credentials;

/**
 * Firebase's PROJECT-WIDE password hashing configuration: one per project,
 * shared by every user, and the signer key in it is a secret.
 *
 * Read from `GET …/admin/v2/projects/{id}/config` → `signIn.hashConfig`. Only
 * the SCRYPT algorithm is understood; anything else is refused by name, because
 * carrying a hash this build cannot verify would produce accounts nobody can
 * log in to.
 */
final readonly class FirebaseHashConfig
{
    private function __construct(
        #[\SensitiveParameter] public string $signerKey,
        public string $saltSeparator,
        public int $rounds,
        public int $memoryCost,
    ) {}

    /** @param array<string,mixed> $hashConfig */
    public static function fromApi(array $hashConfig): self
    {
        $algorithm = strtoupper((string) ($hashConfig['algorithm'] ?? ''));

        if ($algorithm !== 'SCRYPT') {
            throw new \DomainException(\sprintf(
                'The project\'s password hash algorithm is "%s". Only Firebase\'s modified SCRYPT is '
                . 'understood here. Importing accounts anyway would create users whose passwords can '
                . 'never be verified.',
                $algorithm === '' ? '(not reported)' : $algorithm,
            ));
        }

        $signer    = (string) ($hashConfig['signerKey'] ?? '');
        $separator = (string) ($hashConfig['saltSeparator'] ?? '');

        if ($signer === '' || $separator === '') {
            throw new \DomainException(
                'The project\'s hashConfig has no signerKey or saltSeparator. Without them no password '
                . 'can be verified. Check that the credential used has permission to read the '
                . 'project\'s identity configuration (firebaseauth.configs.getHashConfig).',
            );
        }

        $rounds = (int) ($hashConfig['rounds'] ?? 0);
        $memory = (int) ($hashConfig['memoryCost'] ?? 0);

        if ($rounds < 1 || $memory < 1) {
            throw new \DomainException('The project\'s hashConfig reports no rounds or memoryCost.');
        }

        return new self($signer, $separator, $rounds, $memory);
    }

    public function __debugInfo(): array
    {
        return [
            'signerKey'     => '[redacted]',
            'saltSeparator' => '[redacted]',
            'rounds'        => $this->rounds,
            'memoryCost'    => $this->memoryCost,
        ];
    }
}
