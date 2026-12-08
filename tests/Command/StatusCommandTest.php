<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Command;

use PHPUnit\Framework\TestCase;
use Skymoonsun\TranslationBundle\Catalog\Catalog;
use Skymoonsun\TranslationBundle\Catalog\Payload;
use Skymoonsun\TranslationBundle\Command\StatusCommand;
use Skymoonsun\TranslationBundle\Source\SourceResult;
use Skymoonsun\TranslationBundle\Tests\Support\FakeSource;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;

final class StatusCommandTest extends TestCase
{
    private const MESSAGES = [
        'tr' => ['demo.not_found' => 'Kayıt bulunamadı', 'demo.max' => 'En fazla {max} adet', 'demo.only_tr' => 'Sadece TR'],
        'en' => ['demo.not_found' => 'Record not found', 'demo.max' => 'At most {max} items'],
    ];

    public function testReportsLoadedPayload(): void
    {
        $tester = $this->tester(
            new FakeSource('cdn', self::ok('cdn', 1700000000)),
            new FakeSource('redis', SourceResult::empty('key "translations:demo" does not exist')),
            new FakeSource('local', self::ok('local', null)),
        );

        self::assertSame(0, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertStringContainsString('BACKEND/demo', $display);
        self::assertStringContainsString('1700000000', $display);
        self::assertMatchesRegularExpression('/cdn\s.*ok/i', $display);
        self::assertMatchesRegularExpression('/redis\s.*empty/i', $display);
        self::assertMatchesRegularExpression('/local\s.*ok/i', $display);
        self::assertStringContainsString('key "translations:demo" does not exist', $display);
        self::assertMatchesRegularExpression('/^\s*tr\s+3\s*$/m', $display);
        self::assertMatchesRegularExpression('/^\s*en\s+2\s*$/m', $display);
    }

    public function testShowsDisabledAndErrorStates(): void
    {
        $tester = $this->tester(
            new FakeSource('cdn', SourceResult::disabled()),
            new FakeSource('redis', SourceResult::error('Connection refused')),
            new FakeSource('local', self::ok('local', null)),
        );

        self::assertSame(0, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/cdn\s.*disabled/i', $display);
        self::assertMatchesRegularExpression('/redis\s.*error/i', $display);
        self::assertStringContainsString('Connection refused', $display);
    }

    public function testSourceThatThrowsIsShownAsAnError(): void
    {
        $tester = $this->tester(FakeSource::throwing('cdn'), new FakeSource('local', self::ok('local', null)));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('source exploded', $tester->getDisplay());
    }

    public function testFailsWhenNothingLoads(): void
    {
        $tester = $this->tester(
            new FakeSource('cdn', SourceResult::error('down')),
            new FakeSource('redis', SourceResult::empty()),
            new FakeSource('local', SourceResult::empty()),
        );

        self::assertSame(1, $tester->execute([]));
    }

    public function testRefreshReloads(): void
    {
        $cdn = new FakeSource('cdn', self::ok('cdn', 1), self::ok('cdn', 1), self::ok('cdn', 2), self::ok('cdn', 2));
        $tester = $this->tester($cdn);

        $tester->execute([]);
        // One call by the probe, one by the catalog.
        self::assertSame(2, $cdn->calls);
        self::assertMatchesRegularExpression('/Version\s+1\b/', $tester->getDisplay());

        $tester->execute(['--refresh' => true]);
        self::assertSame(4, $cdn->calls);
        self::assertMatchesRegularExpression('/Version\s+2\b/', $tester->getDisplay());
    }

    private function tester(FakeSource ...$sources): CommandTester
    {
        $catalog = new Catalog($sources, null, new FakeSource('offline', SourceResult::empty()), new ArrayAdapter(), 'BACKEND/demo', 3600, 10);

        return new CommandTester(new StatusCommand($catalog, $sources, 'BACKEND/demo'));
    }

    private static function ok(string $source, ?int $version): SourceResult
    {
        return SourceResult::ok(new Payload(self::MESSAGES, $version, $source));
    }
}
