<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/**
 * What to do when the destination ALREADY holds the key.
 *
 * `Fail` is the default and the only one that cannot merge two records: an
 * existing document that this run did not write is, by definition, a different
 * record that happens to share an id. `Skip` and `Replace` are for RESUMING a
 * run that died half way, where the existing rows are this importer's own — the
 * operator says so by choosing one.
 */
enum OnExisting: string
{
    case Fail    = 'fail';
    case Skip    = 'skip';
    case Replace = 'replace';
}
