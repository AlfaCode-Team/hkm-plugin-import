<?php

declare(strict_types=1);

namespace Plugins\Import;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Contracts\ModuleContract;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\EventBus;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Cli\CliPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Http\HttpPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Worker\WorkerPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\LoggerPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\SystemClock;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\Import\API\Contracts\ImportContract;
use Plugins\Import\Application\Services\ImportService;
use Plugins\Import\Infrastructure\Cli\ImportRunCommand;
use Plugins\Import\Infrastructure\Cli\ImportStatusCommand;
use Plugins\Import\Infrastructure\Config\ImportConfig;
use Plugins\Import\Infrastructure\Support\ImportEnvironment;
use Plugins\Import\Infrastructure\Support\Messages;

/**
 * Import — wires the 'data.import' domain.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * NO ROUTES
 * ────────────────────────────────────────────────────────────────────────────
 * An import reads a foreign system with credentials and writes into this one.
 * Exposed over HTTP that is a remote "copy this database into mine" button, so
 * it is a service method and two CLI commands, and the application decides who
 * may call it.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * requires[] IS EMPTY, ON PURPOSE
 * ────────────────────────────────────────────────────────────────────────────
 * `password.legacy` consumes what this plugin carries (foreign password
 * material) but is not called by it, and its credential type is not importable
 * from here. A document store and an HTTP client are each needed by only SOME
 * source/destination pairs — CSV into SQL needs neither — so they are resolved
 * when wanted and named in the error when absent, the same optional-port shape
 * the avatars plugin uses.
 */
final class Provider implements ModuleContract
{
    public function solves(): string
    {
        return 'data.import';
    }

    /** @return list<string> */
    public function requires(): array
    {
        return [];
    }

    /** @return list<class-string> */
    public function exposes(): array
    {
        return [ImportContract::class];
    }

    public function register(ModuleContainer $container): void
    {
        $container->bind(
            ImportContract::class,
            static fn (ModuleContainer $c): ImportService => new ImportService(
                identity: $c->make(Identity::class),
                clock:    $c->has(ClockPort::class) ? $c->make(ClockPort::class) : new SystemClock(),
                eventBus: $c->has(EventBus::class) ? $c->make(EventBus::class) : null,
                logger:   $c->has(LoggerPort::class) ? $c->make(LoggerPort::class) : null,
            ),
        );
    }

    public function boot(HttpPipeline $http, CliPipeline $cli, WorkerPipeline $worker, EventBus $events): void
    {
        // Deferred and registered as INSTANCES: the commands need ports from the
        // CoreContainer, and constructing them on an HTTP build would read
        // configuration nothing on that path uses.
        $cli->defer(static function (CliPipeline $cli): void {
            $env = self::environment($cli->container());

            $cli->command(new ImportRunCommand($env, new Messages()));
            $cli->command(new ImportStatusCommand($env, new Messages()));
        });
    }

    private static function environment(CoreContainer $core): ImportEnvironment
    {
        return new ImportEnvironment(
            config: ImportConfig::fromEnv(),
            locate: static fn (string $port): ?object => $core->has($port) ? $core->make($port) : null,
        );
    }
}
