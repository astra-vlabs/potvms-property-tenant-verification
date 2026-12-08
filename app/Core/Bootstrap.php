<?php

declare(strict_types=1);

namespace App\Core;

use App\Services\Chain\ChainBridgeClient;
use App\Services\Chain\ChainClients;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainMode;
use App\Services\Chain\ChainReader;
use App\Services\Chain\Effects\ChainEffectRegistry;
use App\Services\Chain\Effects\ChainEffects;
use App\Services\DeferredActions;
use App\Services\Mail\ArrayTransport;
use App\Services\Mail\DeliveryLauncher;
use App\Services\Mail\LogTransport;
use App\Services\Mail\MailTransport;
use App\Services\Mail\ProcessDeliveryLauncher;
use App\Services\Mail\SmtpTransport;

/**
 * Builds the container: configuration, database, crypto, sessions, views and routes.
 *
 * Everything else (controllers, services, repositories, guards) is autowired by type.
 */
final class Bootstrap
{
    /**
     * @param SessionStore|null $sessionStore override for tests (ArraySessionStore)
     */
    public static function createContainer(string $basePath, ?SessionStore $sessionStore = null): Container
    {
        $container = new Container();
        App::setContainer($container);

        $config = Config::load($basePath . '/config');
        $container->instance(Config::class, $config);
        date_default_timezone_set((string) $config->get('app.timezone', 'Africa/Harare'));

        $container->set(Database::class, static fn () => new Database($config->require('database')));
        $container->set(Crypto::class, static fn () => Crypto::fromConfig(
            (string) $config->require('app.key'),
            (array) $config->get('app.previous_keys', []),
        ));
        $container->set(Hasher::class, static fn () => new Hasher((string) $config->require('app.hash_pepper')));
        $container->set(Logger::class, static fn () => new Logger($basePath . '/storage/logs'));
        $container->set(SessionStore::class, static fn () => $sessionStore ?? new NativeSessionStore($config));
        $container->set(Navigation::class, static fn () => new Navigation(require $basePath . '/config/navigation.php'));
        $container->set(View::class, static function (Container $c) use ($basePath): View {
            // Every layout gets $chain: the Wallet menu entry and the dev-chain banner (ChainMode::layoutData).
            // The container is held weakly (no View → container cycle keeps a worker pass's container alive).
            $weak = \WeakReference::create($c);

            return new View(
                $basePath . '/app/Views',
                $c->get(Session::class),
                $c->get(Navigation::class),
                $c->get(RequestContext::class),
                static fn (?AuthUser $user): array => ['chain' => $weak->get()?->get(ChainMode::class)->layoutData($user)
                    ?? ['enabled' => false, 'banner' => null]],
            );
        });
        $container->set(Router::class, static function () use ($basePath): Router {
            $router = new Router();
            (require $basePath . '/config/routes.php')($router);

            return $router;
        });
        $container->set(Storage::class, static fn () => new Storage($basePath . '/storage'));
        $container->set(MailTransport::class, static fn (): MailTransport => match ((string) $config->get('mail.driver', 'log')) {
            'smtp' => new SmtpTransport($config->require('mail')),
            'array' => new ArrayTransport(),
            default => new LogTransport(),
        });
        // Queued mail goes out one message per child process (OutboxDispatcher::dispatchIsolated).
        $container->set(DeliveryLauncher::class, static fn (): DeliveryLauncher => new ProcessDeliveryLauncher(
            $basePath,
            (string) $config->get('app.env', 'production'),
        ));
        // Its handler map (kind => service method) and processing slot (config
        // 'deferred_actions.slot_ms') are not autowirable.
        $container->set(DeferredActions::class, static fn (Container $c): DeferredActions => DeferredActions::fromContainer($c));
        // Chain layer (docs/CHAIN-ARCHITECTURE.md): built only when something asks for them, so nothing
        // reads storage/chain/deployment.json or contacts a node while the chain layer is unused.
        $container->set(ChainDeployment::class, static fn (): ChainDeployment => ChainDeployment::fromConfig($config));
        $container->set(ChainReader::class, static fn (): ChainReader => ChainReader::fromConfig($config));
        $container->set(ChainBridgeClient::class, static fn (): ChainBridgeClient => ChainBridgeClient::fromConfig($config));
        // Services reach those three through ChainClients (lazy, so building a service never needs a deployment).
        $container->set(ChainClients::class, static fn (Container $c): ChainClients => new ChainClients($c));
        // What confirmed anchors change in POTVMS: the one registry of effects (ChainEffects, §16).
        $container->set(ChainEffectRegistry::class, static fn (Container $c): ChainEffectRegistry => new ChainEffectRegistry(
            $c,
            ChainEffects::handlers(),
        ));

        return $container;
    }
}
