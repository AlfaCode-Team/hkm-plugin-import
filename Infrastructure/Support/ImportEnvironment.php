<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DocumentStorePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\SystemClock;
use Plugins\Import\Infrastructure\Config\ImportConfig;

/**
 * What a CLI run has to work with: the configuration, and a way to ask for a
 * port WITHOUT assuming it is bound.
 *
 * Every port is optional, because each source and destination needs a
 * different subset — a CSV into MongoDB needs only DocumentStorePort, a
 * Firestore read needs HttpClientPort and no database at all. A missing one
 * becomes a message naming it at the moment it is wanted, not a boot failure.
 */
final class ImportEnvironment
{
    /** @param \Closure(class-string): ?object $locate */
    public function __construct(
        public readonly ImportConfig $config,
        private readonly \Closure $locate,
        private readonly ?ClockPort $clock = null,
    ) {}

    public function documentStore(): DocumentStorePort
    {
        return $this->need(DocumentStorePort::class, 'a document store (mongodb, firestore or your own adapter solving "document.store")');
    }

    public function database(): DatabasePort
    {
        return $this->need(DatabasePort::class, 'a database (the database plugin)');
    }

    public function http(): HttpClientPort
    {
        return $this->need(HttpClientPort::class, 'an HTTP client (the http-client plugin, solving "http.client")');
    }

    public function clock(): ClockPort
    {
        $bound = ($this->locate)(ClockPort::class);

        return $this->clock ?? ($bound instanceof ClockPort ? $bound : new SystemClock());
    }

    /**
     * @template T of object
     * @param class-string<T> $port
     * @return T
     */
    private function need(string $port, string $what): object
    {
        $found = ($this->locate)($port);

        if (!$found instanceof $port) {
            throw new \RuntimeException(\sprintf(
                'This import needs %s, and %s is not bound in the CLI container. Bind it in the project\'s '
                . 'withPorts([...]) — CLI commands resolve ports from the core container, not a request one.',
                $what,
                $port,
            ));
        }

        return $found;
    }
}
