<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Cli;

use AlfacodeTeam\PhpIoCli\AbstractCommand;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DocumentStorePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use Plugins\Import\Infrastructure\Support\ImportEnvironment;
use Plugins\Import\Infrastructure\Support\Messages;

/**
 * `import:status` — which sources have configuration and which destination
 * ports are bound. Prints "configured" or "not configured" and never a value:
 * this is the command somebody pastes into a support ticket.
 */
final class ImportStatusCommand extends AbstractCommand
{
    public function __construct(
        private readonly ImportEnvironment $env,
        private readonly Messages $messages = new Messages(),
        /** @var \Closure(class-string): bool $isBound */
        private readonly ?\Closure $isBound = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->name        = 'import:status';
        $this->description = $this->messages->get('status.description');
    }

    protected function handle(): int
    {
        $m = $this->messages;
        $c = $this->env->config;

        $yes = $m->get('status.yes');
        $no  = $m->get('status.no');

        $bound = fn (string $port): string => $this->bound($port) ? $yes : $no;

        $this->table()->headers(['', ''])->rows([
            [$m->get('status.firestore'), $this->configured($c->firestoreProject !== '' && ($c->firestoreCredentials !== '' || $c->firestoreAccessToken !== '' || $c->firestoreEmulator !== ''))],
            [$m->get('status.supabase'), $this->configured($c->supabaseDsn !== '')],
            [$m->get('status.documents'), $bound(DocumentStorePort::class)],
            [$m->get('status.sql'), $bound(DatabasePort::class)],
            [$m->get('status.http'), $bound(HttpClientPort::class)],
        ])->render();

        return self::SUCCESS;
    }

    private function configured(bool $yes): string
    {
        return $this->messages->get($yes ? 'status.configured' : 'status.not_configured');
    }

    private function bound(string $port): bool
    {
        if ($this->isBound !== null) {
            return ($this->isBound)($port);
        }

        try {
            return match ($port) {
                DocumentStorePort::class => (bool) $this->env->documentStore(),
                DatabasePort::class      => (bool) $this->env->database(),
                default                  => (bool) $this->env->http(),
            };
        } catch (\RuntimeException) {
            return false;
        }
    }
}
