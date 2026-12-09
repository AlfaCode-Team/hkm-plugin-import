<?php

declare(strict_types=1);

namespace Plugins\Import\API\Contracts;

/**
 * Look at a Firestore database without writing anything, anywhere.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * WHY THIS IS A SECOND CONTRACT AND NOT MORE METHODS ON ImportContract
 * ════════════════════════════════════════════════════════════════════════════
 *
 * {@see ImportContract} moves data. Every method on it ends in a write, and a
 * caller holding it can copy a foreign database into this one. This contract
 * cannot: there is no destination anywhere in its signatures, so a module that
 * is given it can read and report and nothing else.
 *
 * That distinction is the point. An operator deciding WHETHER to migrate needs
 * to see what is there first, and making them hold the thing that performs the
 * migration in order to look at it is how a review step turns into an
 * accidental import.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * STILL PRIVILEGED
 * ────────────────────────────────────────────────────────────────────────────
 * Reading is not harmless: this returns real customer records out of a real
 * database, using a credential the application holds. Every method requires the
 * `data:import` permission, checked before a single request leaves. Read-only
 * is a limit on the damage, not a reason to skip the gate.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHAT IT DOES NOT DO
 * ────────────────────────────────────────────────────────────────────────────
 * No query, no filter, no ordering. Firestore's query surface is where the
 * divergences live (an orderBy also filters for existence; `!=` excludes a
 * missing field), and an inspection that quietly dropped documents would be
 * worse than no inspection at all. Everything here is a plain listing in the
 * store's own order.
 */
interface FirestoreInspectionContract
{
    /**
     * Whether a project id AND a credential are both configured.
     *
     * False is an ordinary answer, not an error: a deployment that has never
     * been pointed at Firebase is the normal case, and the console shows a
     * "not configured" panel rather than a stack trace.
     */
    public function configured(): bool;

    /** Credential-free one-liner: which project and database this would read. */
    public function describe(): string;

    /**
     * Collection ids directly under a document, or under the database root.
     *
     * @param string $parentDocument '' for the root, else a document path such
     *                               as `businesses/abc123`
     * @return list<string> ids only, in the order Firestore returns them
     * @throws \AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException not permitted, or not configured
     */
    public function collections(string $parentDocument = ''): array;

    /**
     * One page of documents in a collection, decoded into plain PHP values.
     *
     * Documents that exist only as a PARENT path are included and flagged
     * `exists: false` — they carry no fields of their own but their
     * subcollections are real, and a review that hid them would under-report
     * the subtree beneath them.
     *
     * @param string $collection e.g. `businesses` or `businesses/abc123/loans`
     * @return array{
     *     documents: list<array{id:string, path:string, exists:bool, fields:array<string,mixed>, problem:?string}>,
     *     nextPageToken: ?string
     * }
     * @throws \AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException not permitted, or not configured
     */
    public function documents(string $collection, ?string $pageToken = null): array;

    /**
     * How many documents a collection holds, by walking it.
     *
     * Firestore charges a read per document and has no cheap count on this
     * REST surface, so this is BOUNDED: it stops at $ceiling and says it
     * stopped. A number that silently meant "at least this many" would be
     * read as a total and put in a report.
     *
     * @return array{count:int, truncated:bool}
     * @throws \AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException not permitted, or not configured
     */
    public function countDocuments(string $collection, int $ceiling = 10_000): array;
}
