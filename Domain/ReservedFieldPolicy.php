<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/** What to do with a source field whose NAME the destination reserves (`id`, `_id`). */
enum ReservedFieldPolicy: string
{
    case Refuse = 'refuse';

    /** Rename to `source_<name>`, refusing if THAT name is already present. */
    case Rename = 'rename';
}
