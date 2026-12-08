<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Catalog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Skymoonsun\TranslationBundle\Catalog\Payload;
use Skymoonsun\TranslationBundle\Source\SourceInterface;
use Skymoonsun\TranslationBundle\Source\SourceResult;
use Skymoonsun\TranslationBundle\Tests\Support\ClockedCatalog;
use Skymoonsun\TranslationBundle\Tests\Support\FakeSource;
use Skymoonsun\TranslationBundle\Tests\Support\MemoryLogger;
use Skymoonsun\TranslationBundle\Tests\Support\SpyPool;
use Skymoonsun\TranslationBundle\Tests\Support\ThrowingPool;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * "New instance" below means a second Catalog on the same pool: it stands in
 * for the next request of a PHP-FPM worker, where nothing in-process survives.
 */
final class CatalogTest extends TestCase
{
    private const V1 = ['tr' => ['demo.not_found' => 'v1 tr'], 'en' => ['demo.not_found' => 'v1 en']];
    private const V2 = ['tr' => ['demo.not_found' => 'v2 tr'], 'en' => ['demo.not_found' => 'v2 en']];
    private const V3 = ['tr' => ['demo.not_found' => 'v3 tr'], 'en' => ['demo.not_found' => 'v3 en']];
    private const LOCAL = ['tr' => ['demo.not_found' => 'local tr']];

    private ArrayAdapter $pool;
    private MemoryLogger $logger;

    protected function setUp(): void
    {
        $this->pool = new ArrayAdapter();
        $this->logger = new MemoryLogger();
    }

    public function testUsesFirstSourceWithMessages(): void
    {
        $local = new FakeSource('local', self::ok('local', null, self::LOCAL));
        $catalog = $this->catalog([
            new FakeSource('cdn', SourceResult::error('down')),
            new FakeSource('redis', self::ok('redis', 7, self::V1)),
            $local,
        ]);

        self::assertSame(self::V1, $catalog->messages());
        self::assertSame('redis', $catalog->current()?->source);
        self::assertSame(7, $catalog->current()?->version);
        self::assertSame(0, $local->calls);
    }

    public function testFallsBackToLocal(): void
    {
        $catalog = $this->catalog([
            new FakeSource('cdn', SourceResult::error('down')),
            new FakeSource('redis', SourceResult::empty()),
            new FakeSource('local', self::ok('local', null, self::LOCAL)),
        ]);

        self::assertSame(self::LOCAL, $catalog->messages());
        self::assertSame('local', $catalog->current()?->source);
    }

    public function testAllSourcesFailing(): void
    {
        $catalog = $this->catalog([
            new FakeSource('cdn', SourceResult::error('down')),
            new FakeSource('redis', SourceResult::empty()),
            new FakeSource('local', SourceResult::empty()),
        ]);

        self::assertSame([], $catalog->messages());
        self::assertNull($catalog->current());
        self::assertTrue($this->logger->has('error'));
    }

    public function testDisabledSourcesAreSilent(): void
    {
        $catalog = $this->catalog([
            new FakeSource('cdn', SourceResult::disabled()),
            new FakeSource('redis', SourceResult::disabled()),
            new FakeSource('local', self::ok('local', null, self::LOCAL)),
        ]);

        self::assertSame(self::LOCAL, $catalog->messages());
        self::assertSame([], $this->logger->records);
    }

    public function testErrorSourceLogsAWarning(): void
    {
        $catalog = $this->catalog([
            new FakeSource('cdn', SourceResult::error('boom')),
            new FakeSource('local', self::ok('local', null, self::LOCAL)),
        ]);

        $catalog->messages();

        self::assertTrue($this->logger->has('warning', 'boom'));
        self::assertTrue($this->logger->has('warning', 'cdn'));
        self::assertFalse($this->logger->has('error'));
    }

    public function testSecondCallDoesNotReload(): void
    {
        $cdn = new FakeSource('cdn', self::ok('cdn', 1, self::V1));
        $catalog = $this->catalog([$cdn]);

        $catalog->messages();
        $catalog->messages();

        self::assertSame(1, $cdn->calls);
    }

    public function testNewInstanceReadsThePool(): void
    {
        $this->catalog([new FakeSource('cdn', self::ok('cdn', 1, self::V1))])->messages();

        $cdn = new FakeSource('cdn', self::ok('cdn', 2, self::V2));
        $second = $this->catalog([$cdn]);

        self::assertSame(self::V1, $second->messages());
        self::assertSame(0, $cdn->calls);
        self::assertSame('cdn', $second->current()?->source);
        self::assertSame(1, $second->current()?->version);
    }

    public function testAdoptsRepublishedPayload(): void
    {
        $this->warmPool();

        $second = $this->catalog([], new FakeSource('redis', self::ok('redis', 2, self::V2)));
        self::assertSame(self::V2, $second->messages());
        self::assertSame(2, $second->current()?->version);
        self::assertTrue($this->logger->has('info'));

        $third = $this->catalog([]);
        self::assertSame(self::V2, $third->messages());
        self::assertSame('redis', $third->current()?->source);
    }

    public function testSameVersionChangesNothing(): void
    {
        $this->warmPool();

        $second = $this->catalog([], new FakeSource('redis', self::ok('redis', 1, self::V2)));

        self::assertSame(self::V1, $second->messages());
    }

    public function testVersionSourceWithoutVersionIsIgnored(): void
    {
        $this->warmPool();

        $second = $this->catalog([], new FakeSource('redis', self::ok('redis', null, self::V2)));

        self::assertSame(self::V1, $second->messages());
    }

    public function testThrowingVersionSourceKeepsTheAdoptedPayload(): void
    {
        $this->warmPool();

        $second = $this->catalog([], FakeSource::throwing('redis'));

        self::assertSame(self::V1, $second->messages());
    }

    public function testVersionPollIsThrottledAcrossInstances(): void
    {
        $this->warmPool();
        $this->catalog([], new FakeSource('redis', self::ok('redis', 2, self::V2)))->messages();

        $redis = new FakeSource('redis', self::ok('redis', 3, self::V3));
        $throttled = $this->catalog([], $redis);
        self::assertSame(self::V2, $throttled->messages());
        self::assertSame(0, $redis->calls);

        $later = $this->catalog([], $redis);
        $later->time += 10;
        self::assertSame(self::V3, $later->messages());
        self::assertSame(1, $redis->calls);
    }

    public function testZeroPollSecondsChecksOnEveryNewInstance(): void
    {
        $this->warmPool();
        $this->catalog([], new FakeSource('redis', self::ok('redis', 2, self::V2)), poll: 0)->messages();

        $second = $this->catalog([], new FakeSource('redis', self::ok('redis', 3, self::V3)), poll: 0);

        self::assertSame(self::V3, $second->messages());
    }

    public function testLongRunningInstanceAdoptsRepublishAfterPollInterval(): void
    {
        $redis = new FakeSource('redis', self::ok('redis', 1, self::V1), self::ok('redis', 2, self::V2));
        $catalog = $this->catalog([new FakeSource('cdn', self::ok('cdn', 1, self::V1))], $redis);

        self::assertSame(self::V1, $catalog->messages());
        $catalog->time += 5;
        self::assertSame(self::V1, $catalog->messages());
        self::assertSame(0, $redis->calls);

        $catalog->time += 5;
        self::assertSame(self::V1, $catalog->messages());
        self::assertSame(1, $redis->calls);

        $catalog->time += 10;
        self::assertSame(self::V2, $catalog->messages());
        self::assertSame(2, $redis->calls);
    }

    public function testOfflinePathNeverUsesNetworkSources(): void
    {
        $cdn = new FakeSource('cdn', self::ok('cdn', 1, self::V1));
        $redis = new FakeSource('redis', self::ok('redis', 1, self::V1));
        $catalog = $this->catalog([$cdn, $redis], $redis, new FakeSource('local', self::ok('local', null, self::LOCAL)));

        self::assertSame(self::LOCAL, $catalog->messages(false));
        self::assertSame(0, $cdn->calls);
        self::assertSame(0, $redis->calls);
        self::assertNull($catalog->current());

        self::assertSame(self::V1, $catalog->messages());
        self::assertSame(1, $cdn->calls);
    }

    public function testOfflinePathPrefersThePool(): void
    {
        $this->warmPool();

        $offline = new FakeSource('local', self::ok('local', null, self::LOCAL));
        $redis = new FakeSource('redis', self::ok('redis', 2, self::V2));
        $second = $this->catalog([], $redis, $offline);

        self::assertSame(self::V1, $second->messages(false));
        self::assertSame(0, $offline->calls);
        self::assertSame(0, $redis->calls);
    }

    public function testOfflineSourceIsReadOnce(): void
    {
        $offline = new FakeSource('local', self::ok('local', null, self::LOCAL));
        $catalog = $this->catalog([], null, $offline);

        $catalog->messages(false);
        $catalog->messages(false);

        self::assertSame(1, $offline->calls);
    }

    public function testPoolFailureDoesNotBreakLoading(): void
    {
        $catalog = $this->catalog(
            [new FakeSource('cdn', self::ok('cdn', 1, self::V1))],
            new FakeSource('redis', self::ok('redis', 1, self::V1)),
            pool: new ThrowingPool(),
        );

        self::assertSame(self::V1, $catalog->messages());
        self::assertSame(self::V1, $catalog->messages(false));
        self::assertTrue($this->logger->has('warning', 'read-only'));
    }

    public function testInProcessCopyOutlivesAFailingPoolUntilTtl(): void
    {
        $cdn = new FakeSource('cdn', self::ok('cdn', 1, self::V1), self::ok('cdn', 2, self::V2));
        $catalog = $this->catalog([$cdn], pool: new ThrowingPool());

        self::assertSame(self::V1, $catalog->messages());

        $catalog->time += 3599;
        self::assertSame(self::V1, $catalog->messages());
        self::assertSame(1, $cdn->calls);

        // Age is looked at when the instance next compares itself with the pool.
        $catalog->time += 10;
        self::assertSame(self::V2, $catalog->messages());
        self::assertSame(2, $cdn->calls);
    }

    public function testSourceThatThrowsIsTreatedAsFailed(): void
    {
        $catalog = $this->catalog([
            FakeSource::throwing('cdn'),
            new FakeSource('local', self::ok('local', null, self::LOCAL)),
        ]);

        self::assertSame(self::LOCAL, $catalog->messages());
        self::assertTrue($this->logger->has('warning', 'source exploded'));
    }

    #[DataProvider('pools')]
    public function testFailedLoadIsRetriedOnlyAfterHalfAMinute(CacheItemPoolInterface $pool): void
    {
        $cdn = new FakeSource('cdn', SourceResult::error('down'));
        $catalog = $this->catalog([$cdn], pool: $pool);

        $catalog->messages();
        $catalog->messages();
        self::assertSame(1, $cdn->calls);

        $catalog->time += 20;
        self::assertSame([], $catalog->messages());
        self::assertSame(1, $cdn->calls);

        $catalog->time += 10;
        $catalog->messages();
        self::assertSame(2, $cdn->calls);
    }

    public static function pools(): array
    {
        return ['working pool' => [new ArrayAdapter()], 'broken pool' => [new ThrowingPool()]];
    }

    /**
     * Without this every request of an outage would wait for the same timeouts again.
     */
    public function testFailedLoadIsRememberedAcrossInstances(): void
    {
        $this->catalog([new FakeSource('cdn', SourceResult::error('down'))])->messages();
        $this->logger->records = [];

        $cdn = new FakeSource('cdn', self::ok('cdn', 1, self::V1));
        $second = $this->catalog([$cdn]);
        self::assertSame([], $second->messages());
        self::assertSame(0, $cdn->calls);
        self::assertSame([], $this->logger->records);

        $third = $this->catalog([$cdn]);
        $third->time += 30;
        self::assertSame(self::V1, $third->messages());
        self::assertSame(1, $cdn->calls);
    }

    public function testRefreshIgnoresAnEarlierFailure(): void
    {
        $cdn = new FakeSource('cdn', SourceResult::error('down'), self::ok('cdn', 1, self::V1));
        $catalog = $this->catalog([$cdn]);

        self::assertSame([], $catalog->messages());
        $catalog->refresh();

        self::assertSame(self::V1, $catalog->messages());
        self::assertSame(self::V1, $this->catalog([])->messages());
    }

    public function testPoolEntriesCarryTheirLifetimes(): void
    {
        $pool = new SpyPool();
        $hash = md5('BACKEND/demo');

        $this->catalog([new FakeSource('cdn', self::ok('cdn', 1, self::V1))], pool: $pool)->messages();
        self::assertSame(['remote_translation.payload.'.$hash => 3600], $pool->lifetimes);

        $pool->lifetimes = [];
        $this->catalog([], new FakeSource('redis', self::ok('redis', 2, self::V2)), pool: $pool)->messages();
        self::assertSame(
            ['remote_translation.checked_at.'.$hash => 100, 'remote_translation.payload.'.$hash => 3600],
            $pool->lifetimes,
        );
    }

    public function testFailureMemoIsShortLived(): void
    {
        $pool = new SpyPool();

        $this->catalog([new FakeSource('cdn', SourceResult::error('down'))], pool: $pool)->messages();

        self::assertSame(['remote_translation.failed_at.'.md5('BACKEND/demo') => 30], $pool->lifetimes);
    }

    public function testLoggerFailureDoesNotBreakLoading(): void
    {
        $logger = new class extends AbstractLogger {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('log handler is down');
            }
        };

        $catalog = $this->catalog([
            new FakeSource('cdn', SourceResult::error('down')),
            new FakeSource('local', self::ok('local', null, self::LOCAL)),
        ], logger: $logger);

        self::assertSame(self::LOCAL, $catalog->messages());
    }

    public function testCorruptPoolEntryIsIgnored(): void
    {
        $item = $this->pool->getItem('remote_translation.payload.'.md5('BACKEND/demo'));
        $item->set('not what this bundle wrote');
        $this->pool->save($item);

        $cdn = new FakeSource('cdn', self::ok('cdn', 1, self::V1));

        self::assertSame(self::V1, $this->catalog([$cdn])->messages());
        self::assertSame(1, $cdn->calls);
    }

    public function testRefreshReloads(): void
    {
        $cdn = new FakeSource('cdn', self::ok('cdn', 1, self::V1), self::ok('cdn', 2, self::V2));
        $catalog = $this->catalog([$cdn]);

        self::assertSame(self::V1, $catalog->messages());
        $catalog->refresh();

        self::assertSame(self::V2, $catalog->messages());
        self::assertSame(2, $cdn->calls);
        self::assertSame(self::V2, $this->catalog([])->messages());
    }

    public function testLoadedAtIsTheTimeOfTheFetch(): void
    {
        $first = $this->catalog([new FakeSource('cdn', self::ok('cdn', 1, self::V1))]);
        self::assertNull($first->loadedAt());
        $first->messages();

        $second = $this->catalog([]);
        $second->time += 500;
        $second->messages();

        self::assertSame($first->time, $first->loadedAt());
        self::assertSame($first->time, $second->loadedAt());
    }

    public function testProjectsDoNotShareEntries(): void
    {
        $demo = $this->catalog([new FakeSource('cdn', self::ok('cdn', 1, self::V1))], project: 'BACKEND/demo');
        $other = $this->catalog([new FakeSource('cdn', self::ok('cdn', 1, self::V2))], project: 'BACKEND/other');

        self::assertSame(self::V1, $demo->messages());
        self::assertSame(self::V2, $other->messages());
        self::assertSame(self::V1, $this->catalog([], project: 'BACKEND/demo')->messages());
    }

    /**
     * Leaves version 1 in the shared pool, as an earlier request would have.
     */
    private function warmPool(): void
    {
        $this->catalog([new FakeSource('cdn', self::ok('cdn', 1, self::V1))])->messages();
        $this->logger->records = [];
    }

    /**
     * @param list<SourceInterface> $sources
     */
    private function catalog(
        array $sources,
        ?SourceInterface $versionSource = null,
        ?SourceInterface $offline = null,
        ?CacheItemPoolInterface $pool = null,
        string $project = 'BACKEND/demo',
        int $poll = 10,
        ?LoggerInterface $logger = null,
    ): ClockedCatalog {
        return new ClockedCatalog(
            $sources,
            $versionSource,
            $offline ?? new FakeSource('local', SourceResult::empty()),
            $pool ?? $this->pool,
            $project,
            3600,
            $poll,
            $logger ?? $this->logger,
        );
    }

    /**
     * @param array<string, array<string, string>> $messages
     */
    private static function ok(string $source, ?int $version, array $messages): SourceResult
    {
        return SourceResult::ok(new Payload($messages, $version, $source));
    }
}
