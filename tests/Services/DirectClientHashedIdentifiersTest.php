<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Zenmanage\Api\ApiClient;
use Zenmanage\Cache\CacheInterface;
use Zenmanage\Cache\FileSystemCache;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Flags\Context\Attribute;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Laravel\Services\DirectClient;
use Zenmanage\Rules\RuleEngine;

/**
 * ZEN-2257: the API serves a rules file whose context and segment identifiers are digests, marked with
 * `identifier_hash`. These tests run such a file through the package the way a Laravel app does, with a real
 * `FlagManager` behind `DirectClient`, and check that the Laravel layer neither compares raw identifiers nor loses
 * the marker on the way through the cache.
 *
 * @internal
 */
#[CoversClass(DirectClient::class)]
class DirectClientHashedIdentifiersTest extends TestCase
{
    private const SALT = '0123456789abcdef0123456789abcdef';
    private const OTHER_SALT = 'fedcba9876543210fedcba9876543210';

    // sha256(SALT . ':' . identifier): the shared vectors of the spec (ZEN-2243).
    private const USER_123 = '713c00343f48e46d8df004d15f113adefc282f0ee4f911978ac1e5eee565dd63';
    private const ALICE = 'b1e9eb041fcabf4b96691134e65f11b0d6b22a2783af6f57bb588e921671fe2a';
    private const ALICE_CAPITALIZED = '8604eedc393f685684a24591a7db2341900a115bf77872b0a38d2c4553c359de';
    private const JURGEN = 'bc8f579e2970c047f464d0be6675fda9c079e6ecb9393065b8502fec30ecaa2b';

    private ?string $cacheDirectory = null;

    private MockHandler $api;

    protected function tearDown(): void
    {
        if (null !== $this->cacheDirectory) {
            foreach (array_filter((array) glob($this->cacheDirectory.'/*')) as $file) {
                unlink($file);
            }
            rmdir($this->cacheDirectory);
        }
    }

    public function testAContextRuleMatchesTheListedIdentifierOnly(): void
    {
        $client = $this->client($this->file([$this->flag('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']])]));

        $this->assertSame('rule', $client->withContext(Context::single('user', 'user-123'))->single('mode')->asString());
        $this->assertSame('target', $client->withContext(Context::single('user', 'user-456'))->single('mode')->asString());
        // The digest is not an identifier a caller can give to get the rule's value.
        $this->assertSame('target', $client->withContext(Context::single('user', self::USER_123))->single('mode')->asString());
    }

    public function testASegmentMatchesItsMembersAndNotinIsItsOpposite(): void
    {
        $members = [
            ['identifier' => self::ALICE, 'type' => 'user'],
            ['identifier' => self::JURGEN, 'type' => null],
        ];
        $client = $this->client($this->file([
            $this->flag('segment', 'in', $members),
            $this->flag('segment', 'notin', $members, 'outside'),
        ]));

        $alice = $client->withContext(Context::single('user', 'alice@example.com'));
        $jurgen = $client->withContext(Context::single('organization', 'jürgen-😀'));
        $stranger = $client->withContext(Context::single('user', 'bob@example.com'));

        $this->assertSame('rule', $alice->single('mode')->asString());
        $this->assertSame('rule', $jurgen->single('mode')->asString());
        $this->assertSame('target', $stranger->single('mode')->asString());
        $this->assertSame('target', $alice->single('outside')->asString());
        $this->assertSame('outside', $stranger->single('outside')->asString());
    }

    public function testIdentifiersAreHashedAsGivenWithoutFoldingCase(): void
    {
        $client = $this->client($this->file([$this->flag('context', 'equal', [['identifier' => self::ALICE_CAPITALIZED, 'type' => 'user']])]));

        $this->assertSame('rule', $client->withContext(Context::single('user', 'Alice@example.com'))->single('mode')->asString());
        $this->assertSame('target', $client->withContext(Context::single('user', 'alice@example.com'))->single('mode')->asString());
    }

    public function testAnAttributeRuleStillComparesTheRawValue(): void
    {
        $client = $this->client($this->file([
            $this->flag('attribute', 'equal', ['gold'], 'mode', 'plan'),
        ]));

        $gold = new Context('user', 'someone', 'user-123', [new Attribute('plan', ['gold'])]);
        $silver = new Context('user', 'someone', 'user-123', [new Attribute('plan', ['silver'])]);

        $this->assertSame('rule', $client->withContext($gold)->single('mode')->asString());
        $this->assertSame('target', $client->withContext($silver)->single('mode')->asString());
    }

    public function testAllServesTheRuleValueToAMatchingContext(): void
    {
        $client = $this->client($this->file([$this->flag('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']])]));

        $values = [];
        foreach ($client->withContext(Context::single('user', 'user-123'))->all() as $flag) {
            $values[$flag->getKey()] = $flag->asString();
        }

        $this->assertSame(['mode' => 'rule'], $values);
    }

    public function testAFileWithoutTheMarkerStillComparesRawIdentifiers(): void
    {
        $client = $this->client($this->file([$this->flag('context', 'equal', [['identifier' => 'user-123', 'type' => 'user']])], null));

        $this->assertSame('rule', $client->withContext(Context::single('user', 'user-123'))->single('mode')->asString());
        $this->assertSame('target', $client->withContext(Context::single('user', 'user-456'))->single('mode')->asString());
    }

    public function testTheMarkerSurvivesTheFileCacheAnAppUsesBetweenRequests(): void
    {
        $this->cacheDirectory = sys_get_temp_dir().'/zenmanage-laravel-'.bin2hex(random_bytes(6));
        $cache = new FileSystemCache($this->cacheDirectory);
        $file = $this->file([$this->flag('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']])]);

        // The first request downloads the file and caches it.
        $first = $this->client($file, $cache);
        $this->assertSame('rule', $first->withContext(Context::single('user', 'user-123'))->single('mode')->asString());
        $this->assertSame(0, $this->api->count());

        // The next request has nothing to download. Whatever it reads must still be marked, or `user-123` would be
        // compared with a digest and stop matching.
        $second = $this->client($file, $cache, downloads: 0);
        $this->assertSame('rule', $second->withContext(Context::single('user', 'user-123'))->single('mode')->asString());
        $this->assertSame('target', $second->withContext(Context::single('user', 'user-456'))->single('mode')->asString());
    }

    public function testAWebhookRefreshPicksUpANewSalt(): void
    {
        $cache = new InMemoryCache();
        $before = $this->file([$this->flag('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']])]);
        // A different identifier under another salt, which the API chooses afresh when it rebuilds the file.
        $after = $this->file(
            [$this->flag('context', 'equal', [['identifier' => hash('sha256', self::OTHER_SALT.':user-456'), 'type' => 'user']])],
            ['algorithm' => 'sha256', 'salt' => self::OTHER_SALT],
        );

        $api = new MockHandler([...$this->download($before), ...$this->download($after)]);
        $client = $this->clientFor($api, $cache);
        $old = Context::single('user', 'user-123');
        $new = Context::single('user', 'user-456');

        $this->assertSame('rule', $client->withContext($old)->single('mode')->asString());
        $this->assertSame('target', $client->withContext($new)->single('mode')->asString());

        // This is what `WebhookController` calls.
        $client->refreshRules();

        // The old identifier stops matching and the new one matches, which needs the new salt as well as the new rules.
        $this->assertSame('target', $client->withContext($old)->single('mode')->asString());
        $this->assertSame('rule', $client->withContext($new)->single('mode')->asString());
        $this->assertSame(0, $api->count());
    }

    public function testAMarkerThePackageCannotUseStopsContextRulesOnly(): void
    {
        $client = $this->client($this->file(
            [
                $this->flag('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']]),
                $this->flag('context', 'notequal', [['identifier' => self::USER_123, 'type' => 'user']], 'negated'),
                $this->flag('attribute', 'equal', ['gold'], 'attribute', 'plan'),
            ],
            ['algorithm' => 'md5', 'salt' => self::SALT],
        ));
        $context = new Context('user', 'someone', 'user-123', [new Attribute('plan', ['gold'])]);

        // Neither the rule nor its negation matches, so a flag is never served the wrong way round.
        $this->assertSame('target', $client->withContext($context)->single('mode')->asString());
        $this->assertSame('target', $client->withContext($context)->single('negated')->asString());
        $this->assertSame('attribute', $client->withContext($context)->single('attribute')->asString());
    }

    /**
     * @param array<string, mixed> $file
     */
    private function client(array $file, ?CacheInterface $cache = null, int $downloads = 1): DirectClient
    {
        $responses = [];
        for ($i = 0; $i < $downloads; ++$i) {
            $responses = [...$responses, ...$this->download($file)];
        }
        $this->api = new MockHandler($responses);

        return $this->clientFor($this->api, $cache ?? new InMemoryCache());
    }

    /**
     * What the SDK is answered with to download a rules file: where it is, then the file.
     *
     * @param array<string, mixed> $file
     *
     * @return list<Response>
     */
    private function download(array $file): array
    {
        return [
            new Response(200, [], json_encode(['data' => ['cdn' => 'https://cdn.example.com', 'path' => '/rules.json']], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode($file, JSON_THROW_ON_ERROR)),
        ];
    }

    private function clientFor(MockHandler $api, CacheInterface $cache): DirectClient
    {
        $apiClient = new ApiClient(
            environmentToken: 'srv_test',
            enableUsageReporting: false,
            httpClient: new Client(['handler' => HandlerStack::create($api)]),
        );

        return new DirectClient(new FlagManager($apiClient, $cache, new RuleEngine(), 3600));
    }

    /**
     * @param list<array<string, mixed>>                  $flags
     * @param null|array{algorithm: string, salt: string} $marker null for a file without the marker
     *
     * @return array<string, mixed>
     */
    private function file(array $flags, ?array $marker = ['algorithm' => 'sha256', 'salt' => self::SALT]): array
    {
        $file = ['version' => '2026-12-18', 'flags' => $flags];

        if (null !== $marker) {
            $file['identifier_hash'] = $marker;
        }

        return $file;
    }

    /**
     * A string flag that serves `target`, or its own key when its one rule matches.
     *
     * @param list<mixed> $values
     *
     * @return array<string, mixed>
     */
    private function flag(string $selector, string $comparer, array $values, string $key = 'mode', ?string $subtype = null): array
    {
        return [
            'version' => 'fla_1',
            'type' => 'string',
            'key' => $key,
            'name' => $key,
            'target' => ['version' => 'tar_1', 'value' => ['version' => 'val_1', 'value' => ['string' => 'target']]],
            'rules' => [[
                'version' => 'rul_1',
                'position' => 1,
                'criteria' => [
                    'selector' => $selector,
                    'selector_subtype' => $subtype,
                    'comparer' => $comparer,
                    'values' => $values,
                ],
                'value' => ['version' => 'val_2', 'value' => ['string' => 'mode' === $key ? 'rule' : $key]],
            ]],
        ];
    }
}
