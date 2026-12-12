<?php

declare(strict_types=1);

namespace Zenmanage\Laravel;

use Composer\InstalledVersions;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\ServiceProvider;
use Zenmanage\Config\Config;
use Zenmanage\Flags\FlagManagerInterface;
use Zenmanage\Zenmanage;

/**
 * Service provider for bootstrapping Zenmanage in Laravel applications.
 *
 * Registers the Zenmanage client, flag manager, and facade into the container.
 * Publishes configuration files and sets up the facade alias.
 */
class ZenmanageServiceProvider extends ServiceProvider
{
    private const LARAVEL_CLIENT_AGENT = 'zenmanage-laravel';

    /**
     * @var array<class-string, class-string>
     */
    public $bindings = [
        Contracts\Client::class => Services\DirectClient::class,
    ];

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $configPath = __DIR__.'/../config/zenmanage.php';

        $this->publishes([$configPath => config_path('zenmanage.php')], 'config');
        $this->mergeConfigFrom($configPath, 'zenmanage');

        // The webhook route is opt-in: only register it when the published
        // config has `webhook.enabled` turned on.
        if (true === (bool) config('zenmanage.webhook.enabled', false)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/webhook.php');
        }

        $this->sendUsageReportsWhenWorkEnds();

        // Register the Zenmanage facade alias
        if (true === class_exists(AliasLoader::class)) {
            AliasLoader::getInstance()->alias(
                'Zenmanage',
                Facades\Zenmanage::class
            );
        }
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Zenmanage::class, function () {
            $config = config('zenmanage');

            $configArgs = [
                'environmentToken' => $config['environment_token'] ?? '',
                'cacheTtl' => (int) ($config['cache_ttl'] ?? 3600),
                'cacheBackend' => $config['cache_backend'] ?? 'memory',
                'cacheDirectory' => $config['cache_directory'] ?? null,
                'enableUsageReporting' => (bool) ($config['enable_usage_reporting'] ?? true),
                'apiEndpoint' => $config['api_endpoint'] ?? 'https://api.zenmanage.com',
            ];

            $sdkVersion = $this->resolveLaravelSdkVersion();
            if (true === is_string($sdkVersion) && '' !== $sdkVersion && true === $this->supportsConfigArgument('sdkVersion')) {
                $configArgs['sdkVersion'] = $sdkVersion;
            }

            if (true === $this->supportsConfigArgument('clientAgent')) {
                $configArgs['clientAgent'] = self::LARAVEL_CLIENT_AGENT;
            }

            return new Zenmanage(
                new Config(...$configArgs)
            );
        });

        $this->app->singleton(FlagManagerInterface::class, fn () => $this->app->make(Zenmanage::class)->flags());

        $this->app->bind(Http\Controllers\WebhookController::class, fn () => new Http\Controllers\WebhookController(
            $this->app->make(Contracts\Client::class),
            (string) (config('zenmanage.webhook.secret') ?? '')
        ));
    }

    /**
     * The PHP SDK queues usage reports and sends them when the script ends. A queue worker or an Octane
     * worker doesn't end after each piece of work, so send them when each one does.
     */
    private function sendUsageReportsWhenWorkEnds(): void
    {
        // Runs after the response has gone out, and at the end of each Artisan command and Octane request
        $this->app->terminating(static function (): void {
            Zenmanage::flushUsageReports();
        });

        // Named as strings, because illuminate/queue is not a requirement of this package
        $this->app->make('events')->listen(
            [
                'Illuminate\Queue\Events\JobProcessed',
                'Illuminate\Queue\Events\JobExceptionOccurred',
            ],
            static function (object $event): void {
                // A job on the sync queue runs inside its caller, which must not wait for the reports
                if (true === is_a($event->job ?? null, 'Illuminate\Queue\Jobs\SyncJob')) {
                    return;
                }

                Zenmanage::flushUsageReports();
            }
        );
    }

    private function resolveLaravelSdkVersion(): ?string
    {
        if (false === class_exists(InstalledVersions::class)) {
            return null;
        }

        try {
            if (false === InstalledVersions::isInstalled('zenmanage/zenmanage-laravel')) {
                return null;
            }

            $version = InstalledVersions::getPrettyVersion('zenmanage/zenmanage-laravel');

            return is_string($version) && '' !== $version ? $version : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function supportsConfigArgument(string $argumentName): bool
    {
        static $supportedArguments = null;

        if (null === $supportedArguments) {
            $constructor = (new \ReflectionClass(Config::class))->getConstructor();

            if (null === $constructor) {
                $supportedArguments = [];
            } else {
                $supportedArguments = array_map(
                    static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
                    $constructor->getParameters(),
                );
            }
        }

        return in_array($argumentName, $supportedArguments, true);
    }
}
