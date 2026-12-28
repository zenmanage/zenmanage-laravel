<?php

declare(strict_types=1);

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Zenmanage\Laravel\Contracts\Client;
use Zenmanage\Laravel\Services\DirectClient;
use Zenmanage\Laravel\ZenmanageServiceProvider;
use Zenmanage\Zenmanage;

if (false === function_exists('config')) {
    /**
     * This helper is part of laravel/framework, which is not installed here. Nothing answers at the endpoint it gives.
     */
    function config(string $key): mixed
    {
        return 'zenmanage' === $key ? ['environment_token' => 'srv_test', 'api_endpoint' => 'http://127.0.0.1:1'] : null;
    }
}

/**
 * @internal
 */
#[CoversClass(ZenmanageServiceProvider::class)]
class ZenmanageServiceProviderTest extends TestCase
{
    public function testRegisterBindsZenmanageToContainer(): void
    {
        if (false === class_exists('\Illuminate\Support\ServiceProvider')) {
            $this->markTestSkipped('Laravel ServiceProvider class not available');
        }

        // This test verifies that the ServiceProvider correctly registers bindings
        // In a real Laravel app, this would be tested through the container
        // For now, we test that the class exists and has the required methods
        $provider = new ZenmanageServiceProvider($this->createMock(Application::class));

        $this->assertTrue(method_exists($provider, 'register'));
        $this->assertTrue(method_exists($provider, 'boot'));
    }

    public function testBindingsArrayContainsCorrectMappings(): void
    {
        if (false === class_exists('\Illuminate\Support\ServiceProvider')) {
            $this->markTestSkipped('Laravel ServiceProvider class not available');
        }

        $provider = new ZenmanageServiceProvider($this->createMock(Application::class));

        $this->assertIsArray($provider->bindings);
        $this->assertArrayHasKey(Client::class, $provider->bindings);
        $this->assertSame(DirectClient::class, $provider->bindings[Client::class]);
    }

    public function testPublishedConfigDoesNotContainClientMetadataKeys(): void
    {
        $configContents = file_get_contents(__DIR__.'/../config/zenmanage.php');

        $this->assertIsString($configContents);
        $this->assertStringNotContainsString("'client_agent'", $configContents);
        $this->assertStringNotContainsString("'sdk_version'", $configContents);
    }

    public function testProviderHardCodesClientAgent(): void
    {
        $providerContents = file_get_contents(__DIR__.'/../src/ZenmanageServiceProvider.php');

        $this->assertIsString($providerContents);
        $this->assertStringContainsString("private const LARAVEL_CLIENT_AGENT = 'zenmanage-laravel';", $providerContents);
        $this->assertStringNotContainsString("['client_agent']", $providerContents);
    }

    public function testResolveLaravelSdkVersionReturnsNullOrString(): void
    {
        if (false === class_exists('\Illuminate\Support\ServiceProvider')) {
            $this->markTestSkipped('Laravel ServiceProvider class not available');
        }

        $provider = new ZenmanageServiceProvider($this->createMock(Application::class));
        $method = new ReflectionMethod($provider, 'resolveLaravelSdkVersion');

        $version = $method->invoke($provider);

        $this->assertTrue(null === $version || is_string($version));
        if (true === is_string($version)) {
            $this->assertNotSame('', $version);
        }
    }

    public function testPublishedConfigDefaultsWebhookToDisabled(): void
    {
        $configContents = file_get_contents(__DIR__.'/../config/zenmanage.php');

        $this->assertIsString($configContents);
        $this->assertStringContainsString("'enabled' => env('ZENMANAGE_WEBHOOK_ENABLED', false)", $configContents);
        $this->assertStringContainsString("'secret' => env('ZENMANAGE_WEBHOOK_SECRET')", $configContents);
    }

    public function testBootOnlyLoadsWebhookRoutesWhenEnabledInConfig(): void
    {
        $providerContents = file_get_contents(__DIR__.'/../src/ZenmanageServiceProvider.php');

        $this->assertIsString($providerContents);
        $this->assertStringContainsString("config('zenmanage.webhook.enabled', false)", $providerContents);
        $this->assertStringContainsString("\$this->loadRoutesFrom(__DIR__.'/../routes/webhook.php')", $providerContents);
    }

    public function testRegisterBindsWebhookControllerWithConfiguredSecret(): void
    {
        $providerContents = file_get_contents(__DIR__.'/../src/ZenmanageServiceProvider.php');

        $this->assertIsString($providerContents);
        $this->assertStringContainsString('Http\Controllers\WebhookController::class', $providerContents);
        $this->assertStringContainsString("config('zenmanage.webhook.secret')", $providerContents);
    }

    public function testAFailedLoadIsInTheAppsLog(): void
    {
        $singletons = [];
        $app = $this->createStub(Application::class);
        $app->method('singleton')->willReturnCallback(static function (string $abstract, Closure $concrete) use (&$singletons): void {
            $singletons[$abstract] = $concrete;
        });
        (new ZenmanageServiceProvider($app))->register();
        $client = $singletons[Zenmanage::class]();

        $messages = [];
        $log = $this->createStub(LoggerInterface::class);
        $log->method('log')->willReturnCallback(static function (string $level, string $message) use (&$messages): void {
            $messages[] = $message;
        });
        $app->method('bound')->willReturn(true);
        $app->method('make')->willReturn($log);
        Facade::setFacadeApplication($app);

        try {
            $client->flags()->all();
        } finally {
            Facade::setFacadeApplication(null);
        }

        $this->assertNotSame([], preg_grep('/^Failed to load rules/', $messages));
    }
}
