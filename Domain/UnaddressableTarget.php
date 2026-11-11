<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/** A record whose id or collection the destination cannot hold, and which was not rewritten. */
final class UnaddressableTarget extends \DomainException {}
