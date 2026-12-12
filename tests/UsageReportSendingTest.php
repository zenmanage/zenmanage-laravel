<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Zenmanage\Api\ApiClient;
use Zenmanage\Laravel\ZenmanageServiceProvider;
use Zenmanage\Zenmanage;

/**
 * @internal
 */
#[CoversClass(ZenmanageServiceProvider::class)]
class UsageReportSendingTest extends TestCase
{
    /** @var list<Closure> */
    private array $terminating = [];

    /** @var array<string, Closure> */
    private array $listeners = [];

    private MockHandler $api;

    protected function setUp(): void
    {
        $events = $this->createStub(Dispatcher::class);
        $events->method('listen')->willReturnCallback(function (string $name, Closure $listener): void {
            $this->listeners[$name] = $listener;
        });

        $app = $this->createStub(Application::class);
        $app->method('make')->willReturn($events);
        $app->method('terminating')->willReturnCallback(function (Closure $callback) use ($app): Application {
            $this->terminating[] = $callback;

            return $app;
        });

        $method = new ReflectionMethod(ZenmanageServiceProvider::class, 'sendUsageReportsWhenWorkEnds');
        $method->invoke(new ZenmanageServiceProvider($app));

        $this->api = new MockHandler([new Response(200)]);
        $client = new ApiClient(
            environmentToken: 'srv_test',
            httpClient: new Client(['handler' => HandlerStack::create($this->api)]),
        );
        $client->reportUsage('flag-key');
    }

    protected function tearDown(): void
    {
        Zenmanage::flushUsageReports();
    }

    public function testQueuedReportsAreSentWhenTheApplicationTerminates(): void
    {
        $this->assertCount(1, $this->terminating);
        $this->assertSame(1, $this->api->count());

        ($this->terminating[0])();

        $this->assertSame(0, $this->api->count());
    }

    public function testQueuedReportsAreSentBetweenAWorkersJobs(): void
    {
        $this->assertSame(1, $this->api->count());

        $result = ($this->listeners['Illuminate\Queue\Events\Looping'])();

        $this->assertSame(0, $this->api->count());
        // Anything but null would stop the event, and false would pause the worker
        $this->assertNull($result);
    }

    public function testQueuedReportsAreNotSentInsideAJob(): void
    {
        // A job's timeout is still running when these are raised
        $this->assertSame(['Illuminate\Queue\Events\Looping'], array_keys($this->listeners));
    }
}
