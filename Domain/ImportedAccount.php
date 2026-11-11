<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/** One login account read from an identity source (Firebase Auth, Supabase auth.users). */
final readonly class ImportedAccount
{
    public function __construct(
        public string $sourceId,
        public ?string $email,
        public ?string $displayName,
        public ?string $phone,
        public bool $emailVerified,
        public bool $disabled,
        public ?PasswordMaterial $password,
        public ?string $createdAt = null,
    ) {
        if ($sourceId === '') {
            throw new \InvalidArgumentException('An account needs a source id.');
        }
    }

    public function __debugInfo(): array
    {
        return [
            'sourceId' => $this->sourceId,
            'email'    => $this->email === null ? null : '[present]',
            'password' => $this->password?->describe(),
        ];
    }
}
