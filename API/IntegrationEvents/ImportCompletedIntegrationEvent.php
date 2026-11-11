<?php

declare(strict_types=1);

namespace Plugins\Import\API\IntegrationEvents;

use AlfacodeTeam\PhpServicePlatform\Kernel\Events\Contracts\IntegrationEventContract;

final readonly class ImportCompletedIntegrationEvent implements IntegrationEventContract
{
    public string $version;

    public function __construct(
        public string $kind,
        public int $read,
        public int $written,
        public int $failed,
        public bool $dryRun,
        public string $occurredAt,
    ) {
        $this->version = '1.0';
    }

    public function name(): string
    {
        return 'import.completed';
    }

    public function version(): string
    {
        return $this->version;
    }

    public function payload(): array
    {
        return get_object_vars($this);
    }
}
