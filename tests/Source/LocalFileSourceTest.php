<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Source;

use PHPUnit\Framework\TestCase;
use Skymoonsun\TranslationBundle\Source\LocalFileSource;
use Skymoonsun\TranslationBundle\Source\SourceResult;

final class LocalFileSourceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/remote_translation_'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testLoadsEveryLocaleFile(): void
    {
        $this->write('tr', '{"demo.not_found": "Kayıt bulunamadı"}');
        $this->write('en', '{"demo.not_found": "Record not found"}');

        $result = $this->source()->load();

        self::assertSame(SourceResult::OK, $result->state);
        self::assertNotNull($result->payload);
        self::assertSame('local', $result->payload->source);
        self::assertNull($result->payload->version);
        self::assertSame(
            ['tr' => ['demo.not_found' => 'Kayıt bulunamadı'], 'en' => ['demo.not_found' => 'Record not found']],
            $result->payload->messages,
        );
    }

    public function testMissingLocaleFileIsSkipped(): void
    {
        $this->write('tr', '{"demo.not_found": "Kayıt bulunamadı"}');

        $result = $this->source()->load();

        self::assertSame(SourceResult::OK, $result->state);
        self::assertSame(['tr'], array_keys($result->payload->messages));
    }

    public function testNoFilesIsEmpty(): void
    {
        $result = $this->source()->load();

        self::assertSame(SourceResult::EMPTY, $result->state);
        self::assertNull($result->payload);
    }

    public function testInvalidFileForOneLocaleKeepsTheOthers(): void
    {
        $this->write('tr', '{"demo.not_found": "Kayıt bulunamadı"}');
        $this->write('en', '{broken');

        $result = $this->source()->load();

        self::assertSame(SourceResult::OK, $result->state);
        self::assertSame(['tr'], array_keys($result->payload->messages));
    }

    public function testOnlyInvalidFilesIsAnError(): void
    {
        $this->write('en', '{broken');

        $result = $this->source()->load();

        self::assertSame(SourceResult::ERROR, $result->state);
        self::assertNull($result->payload);
        self::assertStringContainsString($this->dir.'/en.json', $result->detail);
    }

    public function testNonStringEntriesAreDropped(): void
    {
        $this->write('tr', '{"demo.not_found": "Kayıt bulunamadı", "demo.nested": {"a": "b"}, "demo.count": 3}');

        $result = $this->source()->load();

        self::assertSame(['tr' => ['demo.not_found' => 'Kayıt bulunamadı']], $result->payload->messages);
    }

    public function testNameIsLocal(): void
    {
        self::assertSame('local', $this->source()->name());
    }

    private function source(): LocalFileSource
    {
        return new LocalFileSource($this->dir.'/{locale}.json', ['tr', 'en']);
    }

    private function write(string $locale, string $content): void
    {
        file_put_contents($this->dir.'/'.$locale.'.json', $content);
    }
}
