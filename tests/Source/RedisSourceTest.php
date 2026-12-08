<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Source;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Skymoonsun\TranslationBundle\Catalog\PayloadParser;
use Skymoonsun\TranslationBundle\Redis\RedisReader;
use Skymoonsun\TranslationBundle\Source\RedisSource;
use Skymoonsun\TranslationBundle\Source\SourceResult;

final class RedisSourceTest extends TestCase
{
    private const KEY = 'translations:BACKEND:demo';

    private const ENVELOPE = [
        'version' => 1700000000, 'generated_at' => '2023-11-14T22:13:20Z',
        'platform' => 'BACKEND', 'project' => 'demo',
        'projects' => ['BACKEND' => ['demo' => [
            'tr' => ['demo.not_found' => 'Kayıt bulunamadı'],
            'en' => ['demo.not_found' => 'Record not found'],
        ]]],
    ];

    public function testUnconfiguredReaderDisablesWithoutACall(): void
    {
        $reader = $this->createMock(RedisReader::class);
        $reader->method('isConfigured')->willReturn(false);
        $reader->expects(self::never())->method('get');

        self::assertSame(SourceResult::DISABLED, $this->source($reader)->load()->state);
    }

    public function testBlankKeyDisables(): void
    {
        $reader = $this->createMock(RedisReader::class);
        $reader->method('isConfigured')->willReturn(true);
        $reader->expects(self::never())->method('get');

        self::assertSame(SourceResult::DISABLED, $this->source($reader, '')->load()->state);
    }

    public function testLoadsEnvelope(): void
    {
        $reader = $this->readerReturning(json_encode(self::ENVELOPE));
        $reader->expects(self::once())->method('get')->with(self::KEY);

        $result = $this->source($reader)->load();

        self::assertSame(SourceResult::OK, $result->state);
        self::assertNotNull($result->payload);
        self::assertSame('redis', $result->payload->source);
        self::assertSame(1700000000, $result->payload->version);
    }

    public function testLoadsBareMap(): void
    {
        $result = $this->source($this->readerReturning('{"tr":{"demo.not_found":"x"}}'))->load();

        self::assertSame(SourceResult::OK, $result->state);
        self::assertSame(['tr' => ['demo.not_found' => 'x']], $result->payload->messages);
    }

    public function testMissingKeyIsEmpty(): void
    {
        self::assertSame(SourceResult::EMPTY, $this->source($this->readerReturning(null))->load()->state);
    }

    public function testBrokenJsonIsAnError(): void
    {
        self::assertSame(SourceResult::ERROR, $this->source($this->readerReturning('{broken'))->load()->state);
    }

    public function testClientFailureIsReportedAsError(): void
    {
        $reader = $this->createMock(RedisReader::class);
        $reader->method('isConfigured')->willReturn(true);
        $reader->method('get')->willThrowException(new \RuntimeException('Connection refused'));

        $result = $this->source($reader)->load();

        self::assertSame(SourceResult::ERROR, $result->state);
        self::assertSame('Connection refused', $result->detail);
    }

    public function testNameIsRedis(): void
    {
        self::assertSame('redis', $this->source($this->readerReturning(null))->name());
    }

    private function source(RedisReader $reader, string $key = self::KEY): RedisSource
    {
        return new RedisSource($reader, new PayloadParser('BACKEND/demo', ['tr', 'en']), $key);
    }

    private function readerReturning(?string $value): RedisReader&MockObject
    {
        $reader = $this->createMock(RedisReader::class);
        $reader->method('isConfigured')->willReturn(true);
        $reader->method('get')->willReturn($value);

        return $reader;
    }
}
