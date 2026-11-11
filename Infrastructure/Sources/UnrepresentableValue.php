<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Sources;

/** A source value that cannot be carried faithfully to the destination. The record fails; the run does not. */
final class UnrepresentableValue extends \DomainException {}
