<?php

declare(strict_types=1);

namespace Zenmanage\Laravel\Tests\Logging;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Zenmanage\Api\ApiClient;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Laravel\Logging\RulesLogger;
use Zenmanage\Rules\RuleEngine;
use Zenmanage\Zenmanage;

/**
 * In a namespace, unlike the other tests, because PHPStan keeps an internal class inside its own.
 *
 * @internal
 */
#[CoversClass(RulesLogger::class)]
class RulesLoggerTest extends TestCase
{
    /** @var list<string> what the app's log has, as `level: message` */
    private array $logged = [];

    protected function tearDown(): void
    {
        Facade::setFacadeApplication(null);
    }

    #[DataProvider('messages')]
    public function testOnlyWarningsAndErrorsAboutTheRulesReachTheAppsLog(string $level, string $message, bool $isLogged): void
    {
        $this->useLog($this->log());

        (new RulesLogger())->log($level, $message);

        $this->assertSame(true === $isLogged ? ["{$level}: {$message}"] : [], $this->logged);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function messages(): iterable
    {
        foreach (['warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            yield $level => [$level, 'Failed to load rules', true];
        }

        foreach (['debug', 'info', 'notice'] as $level) {
            yield $level => [$level, 'Fetching rules from API', false];
        }

        yield 'another subject' => ['error', 'Failed to report flag usage', false];
    }

    /**
     * The filter goes by the wording of the SDK, so this runs the SDK itself. If it fails after an update of the SDK,
     * check what each message says now and if an app should get it.
     */
    public function testWhatTheSdkLogsAboutUsageAndSingleFlagsStaysOut(): void
    {
        $this->useLog($this->log());

        $fromTheSdk = [];
        $sdk = $this->sdk([
            ...array_fill(0, 3, new Response(500)),
            new Response(200, [], '{"data": {"cdn": "https://cdn.example.com", "path": "/rules.json"}}'),
            new Response(200, [], '{"version": "1", "flags": [{"version": "fla_1", "type": "string", "key": "no-value", "name": "No value", "target": [], "rules": []}]}'),
            ...array_fill(0, 3, new Response(500)),
        ], $fromTheSdk);

        $sdk->single('no-value', 'default');
        $sdk->refreshRules();
        Zenmanage::flushUsageReports();

        $this->assertContains('Skipping flag with no value; falling back to default', $fromTheSdk);
        $this->assertContains('Failed to report flag usage after all retries', $fromTheSdk);
        $this->assertSame([
            'warning: Failed to fetch rules, retrying',
            'warning: Failed to fetch rules, retrying',
            'error: Failed to fetch rules',
        ], array_slice($this->logged, 0, 3));
        $this->assertStringStartsWith('warning: Failed to load rules, falling back to configured defaults', $this->logged[3] ?? '');
        $this->assertCount(4, $this->logged);
    }

    public function testTheLogIsLookedUpForEachMessage(): void
    {
        $logger = new RulesLogger();
        $this->useLog($this->createStub(LoggerInterface::class));
        $logger->warning('Failed to load rules');

        $log = $this->createMock(LoggerInterface::class);
        $log->expects($this->once())->method('log')->with('warning', 'Failed to load rules', ['error' => 'timeout']);
        $this->useLog($log);
        $logger->warning('Failed to load rules', ['error' => 'timeout']);
    }

    public function testAnAppWithoutALogIsLeftAlone(): void
    {
        $logger = new RulesLogger();
        $logger->warning('Failed to load rules');

        $app = $this->createMock(Application::class);
        $app->method('bound')->willReturn(false);
        $app->expects($this->never())->method('make');
        Facade::setFacadeApplication($app);

        $logger->warning('Failed to load rules');
    }

    public function testALogThatFailsDoesNotBreakAFlagCheck(): void
    {
        $log = $this->createMock(LoggerInterface::class);
        $log->expects($this->once())->method('log')->willThrowException(new \UnexpectedValueException('laravel.log could not be opened'));
        $this->useLog($log);

        (new RulesLogger())->warning('Failed to load rules');
    }

    private function useLog(LoggerInterface $log): void
    {
        $app = $this->createStub(Application::class);
        $app->method('bound')->willReturnCallback(static fn (string $name): bool => 'log' === $name);
        $app->method('make')->willReturn($log);
        Facade::setFacadeApplication($app);
    }

    private function log(): LoggerInterface
    {
        return $this->recorder(function (string $level, string $message): void {
            $this->logged[] = "{$level}: {$message}";
        });
    }

    /**
     * The SDK as the service provider builds it, but answered by a mock API.
     *
     * @param list<Response> $responses
     * @param list<string>   $fromTheSdk gets each message the SDK logs
     */
    private function sdk(array $responses, array &$fromTheSdk): FlagManager
    {
        $logger = new RulesLogger();
        $listener = $this->recorder(static function (string $level, string $message, array $context) use ($logger, &$fromTheSdk): void {
            $fromTheSdk[] = $message;
            $logger->log($level, $message, $context);
        });
        $apiClient = new ApiClient(
            environmentToken: 'srv_test',
            logger: $listener,
            httpClient: new Client(['handler' => HandlerStack::create(new MockHandler($responses))]),
        );

        return new FlagManager($apiClient, new InMemoryCache(), new RuleEngine(), 3600, $listener);
    }

    /**
     * @param \Closure(string, string, array<mixed>): void $record
     */
    private function recorder(\Closure $record): LoggerInterface
    {
        return new class($record) extends AbstractLogger {
            /**
             * @param \Closure(string, string, array<mixed>): void $record
             */
            public function __construct(private \Closure $record) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (true === is_string($level)) {
                    ($this->record)($level, (string) $message, $context);
                }
            }
        };
    }
}
