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
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use Plugins\Import\API\Contracts\FirestoreInspectionContract;
use Plugins\Import\API\Contracts\ImportContract;
use Plugins\Import\Application\Ports\FirestoreReader;
use Plugins\Import\Application\Services\FirestoreInspectionService;
use Plugins\Import\Application\Services\ImportService;
use Plugins\Import\Infrastructure\Cli\ImportRunCommand;
use Plugins\Import\Infrastructure\Cli\ImportStatusCommand;
use Plugins\Import\Infrastructure\Config\ImportConfig;
use Plugins\Import\Infrastructure\Sources\FirestoreValueDecoder;
use Plugins\Import\Infrastructure\Support\FirestoreFactory;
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
        return [ImportContract::class, FirestoreInspectionContract::class];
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

        // PUBLIC, and deliberately a SEPARATE binding from ImportContract: a
        // module that only needs to look at the source asks for this one and
        // is then structurally unable to perform an import. See the contract.
        $container->bind(
            FirestoreInspectionContract::class,
            static function (ModuleContainer $c): FirestoreInspectionService {
                $config = ImportConfig::fromEnv();

                return new FirestoreInspectionService(
                    identity: $c->make(Identity::class),
                    // base64 rather than refuse: a REVIEW must not fail a whole
                    // page because one field holds a blob. Nothing is written,
                    // so the type change an import would have to opt into
                    // cannot reach any destination from here.
                    decoder:  new FirestoreValueDecoder(true),
                    // Deferred: resolving the HTTP client and exchanging a
                    // service-account credential for an access token are both
                    // things a request that never inspects must not pay for.
                    makeReader: static fn (): FirestoreReader => FirestoreFactory::reader(
                        $config,
                        // Optional for the same reason every other port here
                        // is. Absent, this throws naming the port, and the
                        // service turns that into a ServiceException.
                        $c->has(HttpClientPort::class)
                            ? $c->make(HttpClientPort::class)
                            : throw new \RuntimeException(
                                'Inspecting Firestore needs ' . HttpClientPort::class
                                . ' (the http-client plugin, solving "http.client"), which is not bound.',
                            ),
                        $c->has(ClockPort::class) ? $c->make(ClockPort::class) : new SystemClock(),
                    ),
                    projectId:         $config->firestoreProject,
                    database:          $config->firestoreDatabase,
                    credentialPresent: FirestoreFactory::configured($config),
                    emulator:          $config->firestoreEmulator !== '',
                );
            },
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
