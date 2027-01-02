<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Http\JsonResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Zenmanage\Api\ApiClientInterface;
use Zenmanage\Api\Response\RulesResponse;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Flags\DefaultsCollection;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Laravel\Services\DirectClient;
use Zenmanage\Rules\RuleEngine;

/**
 * Wires DirectClient to a real FlagManager to check which use of all() counts as using a flag.
 *
 * @internal
 */
#[CoversClass(DirectClient::class)]
class DirectClientLazyUsageTest extends TestCase
{
    /** @var list<array{string, null|Context, mixed}> */
    private array $reports = [];

    private DirectClient $client;

    protected function setUp(): void
    {
        $api = $this->createStub(ApiClientInterface::class);
        $api->method('getRules')->willReturn(RulesResponse::fromArray(['version' => '1', 'flags' => [
            $this->flagData('promo', ['boolean' => true]),
            $this->flagData('mode', ['string' => 'a']),
        ]]));
        $api->method('reportUsage')->willReturnCallback(
            function (string $key, ?Context $context = null, mixed $default = null): void {
                $this->reports[] = [$key, $context, $default];
            }
        );

        $this->client = new DirectClient(new FlagManager($api, new InMemoryCache(), new RuleEngine(), 60));
    }

    public function testReturningAllFlagsAsJsonReportsNothing(): void
    {
        $response = new JsonResponse($this->client->all());

        $this->assertStringContainsString('"key":"promo"', (string) $response->getContent());
        $this->assertSame([], $this->reports);
    }

    public function testAFlagFromAllReportsOnceWhenItsValueIsRead(): void
    {
        if (-1 === version_compare((string) InstalledVersions::getVersion('zenmanage/zenmanage-php'), '5.7')) {
            $this->markTestSkipped('Needs zenmanage-php 5.7.0');
        }

        $context = Context::single('user', 'user-123');
        $client = $this->client
            ->withContext($context)
            ->withDefaults(DefaultsCollection::fromArray(['promo' => false]))
        ;

        foreach ($client->all() as $flag) {
            if ('promo' === $flag->getKey()) {
                $this->assertSame([true, true], [$flag->isEnabled(), $flag->asBool()]);
            }
        }

        $this->assertSame([['promo', $context, false]], $this->reports);
    }

    public function testReportUsagePassesTheDefaultOn(): void
    {
        $this->client->reportUsage('promo', null, false);

        $this->assertSame([['promo', null, false]], $this->reports);
    }

    /**
     * @param array<string, mixed> $value
     *
     * @return array<string, mixed>
     */
    private function flagData(string $key, array $value): array
    {
        return [
            'version' => '1',
            'type' => array_key_first($value),
            'key' => $key,
            'name' => $key,
            'target' => ['value' => ['value' => $value]],
            'rules' => [],
        ];
    }
}
