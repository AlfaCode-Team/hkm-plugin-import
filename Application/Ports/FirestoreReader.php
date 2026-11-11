<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

/**
 * The two Firestore REST calls a COMPLETE traversal needs, and nothing else.
 *
 * Neither can be expressed through DocumentStorePort: that port queries one
 * collection by name and has no way to list the subcollections of a document
 * or to see a document that exists only as a parent path.
 */
interface FirestoreReader
{
    /**
     * `POST …/documents[/{parent}]:listCollectionIds`.
     *
     * @param string $parentDocument '' for the database root, else `users/u1`
     * @return array{ids: list<string>, nextPageToken: ?string}
     */
    public function listCollectionIds(string $parentDocument, ?string $pageToken): array;

    /**
     * `GET …/documents/{collection}` with `showMissing=true`.
     *
     * `showMissing` is what makes a parent path with no document of its own
     * appear in the listing at all — without it its subtree is unreachable.
     *
     * @param string $collection e.g. `users` or `users/u1/orders`
     * @return array{documents: list<array<string,mixed>>, nextPageToken: ?string}
     */
    public function listDocuments(string $collection, ?string $pageToken): array;

    /** The prefix every document `name` starts with, ending in `/documents/`. */
    public function documentsPrefix(): string;

    public function describe(): string;
}
