<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Zenmanage\Api\ApiClient;
use Zenmanage\Cache\CacheInterface;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Exception\CacheException;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Laravel\Http\Controllers\WebhookController;
use Zenmanage\Laravel\Services\DirectClient;
use Zenmanage\Rules\RuleEngine;

/**
 * When the rules are loaded, seen from this package: by the webhook, by a long-running worker, and by copies of its
 * client. The PHP SDK does the loading, so these tests run it for real. Only the API is a mock.
 *
 * @internal
 */
#[CoversClass(DirectClient::class)]
#[CoversClass(WebhookController::class)]
class RulesLoadingTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';

    private MockHandler $api;

    protected function setUp(): void
    {
        $this->api = new MockHandler();
    }

    public function testTheWebhookDoesNotWaitAfterAFailedLoad(): void
    {
        $this->needsAnSdkThatWaits();
        $client = $this->client();

        $this->apiFails();
        $this->assertSame('default', $client->single('mode', 'default')->asString());

        $this->apiServes('new');
        $this->assertSame('default', $client->single('mode', 'default')->asString(), 'a flag check has to wait');
        $this->assertSame(200, $this->callWebhook($client));
        $this->assertSame('new', $client->single('mode', 'default')->asString());
    }

    public function testAFailedWebhookKeepsTheOldRulesUntilTheWaitIsOver(): void
    {
        $this->needsAnSdkThatWaits();
        $client = $this->client(cacheTtl: 1);

        $this->apiServes('old');
        $this->assertSame('old', $client->single('mode')->asString());

        $this->apiFails();
        $this->assertSame(503, $this->callWebhook($client));

        $this->apiServes('new');
        $this->assertSame('old', $client->single('mode')->asString());

        usleep(1_050_000);
        $this->assertSame('new', $client->single('mode')->asString());
    }

    public function testTheWebhookFailsWhenOtherRequestsWouldNotGetTheNewRules(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('set')->willThrowException(new CacheException('The disk is full'));
        $client = $this->client($cache);

        $this->apiServes('new');
        $this->assertSame(503, $this->callWebhook($client));

        // The rules did arrive, so the process that has them uses them
        $this->assertSame('new', $client->single('mode')->asString());
    }

    public function testAWorkerLoadsTheRulesAgainAfterTheCacheTtl(): void
    {
        $this->needsAnSdkThatWaits();
        $client = $this->client(cacheTtl: 1);

        $this->apiServes('old');
        $this->assertSame('old', $client->single('mode')->asString());

        $this->apiServes('new');
        $this->assertSame('old', $client->single('mode')->asString());

        usleep(1_050_000);
        $this->assertSame('new', $client->single('mode')->asString());
    }

    public function testARefreshReachesTheCopiesOfAClient(): void
    {
        $this->needsAnSdkThatWaits();
        $client = $this->client();
        $copy = $client->withContext(Context::single('user', 'user-123'));

        $this->apiServes('old');
        $this->assertSame('old', $copy->single('mode')->asString());
        $this->assertSame('old', $client->single('mode')->asString());

        $this->apiServes('new');
        $client->refreshRules();
        $this->assertSame('new', $copy->single('mode')->asString());
    }

    /**
     * The first zenmanage-php release after 5.5.0 waits after a failed load, loads the rules again after the cache TTL,
     * and has copies share them.
     */
    private function needsAnSdkThatWaits(): void
    {
        if (false === class_exists('Zenmanage\Flags\RuleStore')) {
            $this->markTestSkipped('The installed zenmanage-php is 5.5.0 or older, which keeps the rules it has and does not wait after a failed load.');
        }
    }

    private function client(?CacheInterface $cache = null, int $cacheTtl = 3600): DirectClient
    {
        $apiClient = new ApiClient(
            environmentToken: 'srv_test',
            enableUsageReporting: false,
            httpClient: new Client(['handler' => HandlerStack::create($this->api)]),
        );

        return new DirectClient(new FlagManager($apiClient, $cache ?? new InMemoryCache(), new RuleEngine(), $cacheTtl));
    }

    private function callWebhook(DirectClient $client): int
    {
        $request = Request::create('/zenmanage/webhook', 'POST', content: '{}', server: [
            'HTTP_X_ZENMANAGE_SIGNATURE' => 'sha256='.hash_hmac('sha256', '{}', self::SECRET),
        ]);

        return (new WebhookController($client, self::SECRET))($request)->getStatusCode();
    }

    /**
     * Fail the next load, which asks up to three times.
     */
    private function apiFails(): void
    {
        $this->api->reset();
        $this->api->append(...array_fill(0, 3, new Response(500)));
    }

    /**
     * Answer the next load with one flag, `mode`. A load after that fails, because the mock has no answer left.
     */
    private function apiServes(string $value): void
    {
        $this->api->reset();
        $this->api->append(
            new Response(200, [], '{"data": {"cdn": "https://cdn.example.com", "path": "/rules.json"}}'),
            new Response(200, [], json_encode(['version' => '1', 'flags' => [[
                'version' => 'fla_1',
                'type' => 'string',
                'key' => 'mode',
                'name' => 'mode',
                'target' => ['version' => 'tar_1', 'value' => ['version' => 'val_1', 'value' => ['string' => $value]]],
                'rules' => [],
            ]]], JSON_THROW_ON_ERROR)),
        );
    }
}
