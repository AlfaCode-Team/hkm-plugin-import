<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Sources;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use Plugins\Import\Application\Credentials\FirebaseHashConfig;
use Plugins\Import\Application\Credentials\ForeignPasswordMapper;
use Plugins\Import\Application\Pagination\TokenPager;
use Plugins\Import\Application\Ports\AccountSource;
use Plugins\Import\Application\Ports\FirebaseAuthReader;
use Plugins\Import\Domain\ImportedAccount;

/**
 * Firebase Authentication users, with their password hashes carried across.
 *
 * Paginated on `nextPageToken` only. (Appwrite's version also stops when a
 * page holds fewer than `maxResults` users — the same short-page assumption as
 * its Firestore code.)
 *
 * The project's hash configuration is read ONCE, validated, and held only in
 * this object's memory: the signer key never reaches a row, a report or a log.
 * An account with a password hash that cannot be carried (unreadable config, an
 * algorithm this build does not understand) STOPS the run, rather than being
 * imported without its password.
 */
final class FirebaseAuthSource implements AccountSource
{
    private ?FirebaseHashConfig $config = null;
    private ?string $configProblem      = null;

    public function __construct(
        private readonly FirebaseAuthReader $reader,
        private readonly ForeignPasswordMapper $mapper = new ForeignPasswordMapper(),
        private readonly int $maxPages = 1_000_000,
    ) {}

    public function accounts(): iterable
    {
        $this->loadConfig();

        $users = TokenPager::items(
            function (?string $token): array {
                $page = $this->reader->downloadAccounts($token);

                return [$page['users'], $page['nextPageToken']];
            },
            $this->maxPages,
        );

        foreach ($users as $user) {
            yield $this->account($user);
        }
    }

    public function label(): string
    {
        return 'firebase:' . $this->reader->project();
    }

    public function describe(): string
    {
        return $this->reader->describe();
    }

    private function loadConfig(): void
    {
        try {
            $this->config = FirebaseHashConfig::fromApi($this->reader->hashConfig());
        } catch (\DomainException | GatewayException $e) {
            // Not fatal yet: a project of only Google/phone sign-ins has no
            // passwords and needs no config. It becomes fatal at the first
            // user who does have one.
            $this->configProblem = $e->getMessage();
        }
    }

    /** @param array<string,mixed> $user */
    private function account(array $user): ImportedAccount
    {
        $id = (string) ($user['localId'] ?? '');

        if ($id === '') {
            throw new GatewayException('Firebase returned a user with no localId.', layer: 'gateway.import.firebase');
        }

        $hash     = (string) ($user['passwordHash'] ?? '');
        $password = null;

        if ($hash !== '') {
            if ($this->config === null) {
                throw new GatewayException(
                    'User ' . $id . ' has a password hash but the project\'s hash configuration is '
                    . 'unusable: ' . ($this->configProblem ?? 'unknown') . ' Importing the account without '
                    . 'its password is refused.',
                    layer: 'gateway.import.firebase',
                );
            }

            $password = $this->mapper->fromFirebase($hash, (string) ($user['salt'] ?? ''), $this->config);
        }

        $created = isset($user['createdAt']) && is_numeric($user['createdAt'])
            ? gmdate('Y-m-d\TH:i:s\Z', intdiv((int) $user['createdAt'], 1000))
            : null;

        return new ImportedAccount(
            sourceId:      $id,
            email:         isset($user['email']) ? (string) $user['email'] : null,
            displayName:   isset($user['displayName']) ? (string) $user['displayName'] : null,
            phone:         isset($user['phoneNumber']) ? (string) $user['phoneNumber'] : null,
            emailVerified: (bool) ($user['emailVerified'] ?? false),
            disabled:      (bool) ($user['disabled'] ?? false),
            password:      $password,
            createdAt:     $created,
        );
    }
}
