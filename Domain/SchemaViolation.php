<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/** A value that does not fit the type the schema DECLARED for it. */
final class SchemaViolation extends \DomainException {}
