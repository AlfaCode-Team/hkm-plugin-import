<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

enum WriteOutcome: string
{
    case Written   = 'written';
    case Replaced  = 'replaced';
    /** Already present and the run was told to leave it. */
    case Skipped   = 'skipped';
    /** Already present and the run was NOT told it was its own. Nothing written. */
    case Collision = 'collision';
    /** The destination cannot hold this record (no schema, bad value). Nothing written. */
    case Refused   = 'refused';
}
