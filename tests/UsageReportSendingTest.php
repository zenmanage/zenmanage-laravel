<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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

    private object $syncJob;

    protected function setUp(): void
    {
        // illuminate/queue is not installed here, and only the class name matters, so this stands in for it
        $this->syncJob = new class {};
        if (false === class_exists('Illuminate\Queue\Jobs\SyncJob', false)) {
            class_alias($this->syncJob::class, 'Illuminate\Queue\Jobs\SyncJob');
        }

        $events = $this->createStub(Dispatcher::class);
        $events->method('listen')->willReturnCallback(function (array $names, Closure $listener): void {
            foreach ($names as $name) {
                $this->listeners[$name] = $listener;
            }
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

    #[DataProvider('jobEvents')]
    public function testQueuedReportsAreSentAfterAQueuedJob(string $event): void
    {
        ($this->listeners[$event])((object) ['job' => new stdClass()]);

        $this->assertSame(0, $this->api->count());
    }

    #[DataProvider('jobEvents')]
    public function testAJobOnTheSyncQueueDoesNotWaitForTheReports(string $event): void
    {
        ($this->listeners[$event])((object) ['job' => $this->syncJob]);

        $this->assertSame(1, $this->api->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function jobEvents(): array
    {
        return [
            'processed' => ['Illuminate\Queue\Events\JobProcessed'],
            'failed' => ['Illuminate\Queue\Events\JobExceptionOccurred'],
        ];
    }
}
