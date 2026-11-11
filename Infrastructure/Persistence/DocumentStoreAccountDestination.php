<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\Document\DocumentStoreException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DocumentStorePort;
use Plugins\Import\Application\Ports\AccountDestination;
use Plugins\Import\Application\Ports\WriteOutcome;
use Plugins\Import\Application\Ports\WriteResult;
use Plugins\Import\Domain\ImportedAccount;
use Plugins\Import\Domain\OnExisting;

/**
 * Accounts as documents in `import_accounts`.
 *
 * The id is `rawurlencode(source) . ':' . rawurlencode(source_id)`. rawurlencode
 * escapes `:`, so the join is injective: no two (source, id) pairs share a
 * document id.
 */
final class DocumentStoreAccountDestination implements AccountDestination
{
    public const COLLECTION = 'import_accounts';

    public function __construct(private readonly DocumentStorePort $store) {}

    public function write(array $batch, string $source, OnExisting $onExisting): array
    {
        $results     = [];
        $consecutive = 0;

        foreach ($batch as $account) {
            try {
                $results[]   = $this->one($account, $source, $onExisting);
                $consecutive = 0;
            } catch (DocumentStoreException | \InvalidArgumentException $e) {
                if (++$consecutive >= DocumentStoreDestination::CONSECUTIVE_LIMIT) {
                    throw $e;
                }

                $results[] = WriteResult::refused($e->getMessage());
            }
        }

        return $results;
    }

    public function describe(): string
    {
        return 'document collection ' . self::COLLECTION . ' on ' . $this->store->describe();
    }

    private function one(ImportedAccount $a, string $source, OnExisting $onExisting): WriteResult
    {
        $id  = rawurlencode($source) . ':' . rawurlencode($a->sourceId);
        $doc = [
            'source'         => $source,
            'source_id'      => $a->sourceId,
            'email'          => $a->email,
            'display_name'   => $a->displayName,
            'phone'          => $a->phone,
            'email_verified' => $a->emailVerified,
            'disabled'       => $a->disabled,
            'password'       => $a->password?->toArray(),
            'source_created_at' => $a->createdAt,
        ];

        if ($this->store->create(self::COLLECTION, $id, $doc)) {
            return WriteResult::of(WriteOutcome::Written);
        }

        return match ($onExisting) {
            OnExisting::Fail    => WriteResult::of(WriteOutcome::Collision, 'import_accounts already holds this account, and this run did not write it.'),
            OnExisting::Skip    => WriteResult::of(WriteOutcome::Skipped),
            OnExisting::Replace => $this->replace($id, $doc),
        };
    }

    /** @param array<string,mixed> $doc */
    private function replace(string $id, array $doc): WriteResult
    {
        $this->store->put(self::COLLECTION, $id, $doc);

        return WriteResult::of(WriteOutcome::Replaced);
    }
}
