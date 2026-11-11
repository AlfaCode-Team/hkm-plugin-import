<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

final class IdCollisionException extends \DomainException
{
    public function __construct(
        public readonly string $destination,
        public readonly string $claimedBy,
        public readonly string $attemptedBy,
    ) {
        parent::__construct(\sprintf(
            'Two different source records map to the same destination "%s": %s and %s. '
            . 'Importing both would merge them into one record, which is data loss that nothing '
            . 'afterwards reveals. Neither the second record nor anything is rewritten to make it fit.',
            $destination,
            $claimedBy,
            $attemptedBy,
        ));
    }
}
