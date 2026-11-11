<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DriverAware;

/** Quote an identifier the way the connected driver wants. Identifiers are validated upstream. */
final class SqlQuoting
{
    private function __construct() {}

    public static function ident(DatabasePort $db, string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $name) !== 1) {
            throw new \InvalidArgumentException('Refusing to interpolate identifier "' . preg_replace('/[^\x20-\x7E]/', '?', $name) . '" into SQL.');
        }

        return ($db instanceof DriverAware && $db->driver() === 'mysql') ? '`' . $name . '`' : '"' . $name . '"';
    }
}
