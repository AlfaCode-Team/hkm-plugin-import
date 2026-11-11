<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

enum IdPolicy: string
{
    /**
     * An id the destination cannot hold is REFUSED, and the record is reported
     * as failed. Nothing is changed to make it fit. The default, because a
     * refusal is visible and a rewrite is not.
     */
    case Strict = 'strict';

    /**
     * An id the destination cannot hold is replaced by `x-` + the hex of the
     * original bytes. Deterministic and injective, so the original is
     * recoverable — and still claimed in the {@see IdLedger}, because a
     * source can contain a genuine id that already looks like `x-6162`.
     */
    case Rewrite = 'rewrite';
}
