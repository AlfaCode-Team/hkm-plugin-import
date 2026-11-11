<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/**
 * One document or row read from a source.
 *
 * `$exists` is the field-less-document distinction made explicit.
 * Firestore can return a path that HAS NO DOCUMENT of its own because
 * something is nested beneath it ("a missing document"); it also holds
 * perfectly real documents whose map is empty. Both arrive with no `fields`
 * key, so `$fields === []` cannot tell them apart. The source decides, from
 * what the server actually said, and records the answer here:
 *
 *  - `exists = true,  fields = []`  a real, empty document   → written as `{}`
 *  - `exists = false, fields = []`  a parent path with a subtree → NOT written,
 *                                   but the subtree under it is still traversed
 *
 * Neither is ever dropped on the grounds of having no fields.
 */
final readonly class ImportRecord
{
    /** @param array<string,mixed> $fields */
    public function __construct(
        public SourcePath $path,
        public array $fields,
        public bool $exists = true,
        /**
         * Why this record could not be READ faithfully (an unrepresentable
         * value, a row that does not fit its declared schema). Set instead of
         * throwing, so one bad record fails itself and the run — and the
         * subtree under it — carries on.
         */
        public ?string $problem = null,
        /**
         * Which record in the SOURCE this is, when the path alone cannot say.
         * A CSV row's path is built from its id cell, so two rows with the same
         * id have the SAME path — and the id ledger would take them for one
         * record seen twice rather than two records fighting for one key. The
         * source says "row 3" / "item 7" here, which is what makes them
         * different origins. Null means the path is unique by construction
         * (Firestore, a primary key).
         */
        public ?string $origin = null,
    ) {}

    /** Unique label of this record within its source. */
    public function origin(): string
    {
        return $this->origin ?? $this->path->toString();
    }
}
