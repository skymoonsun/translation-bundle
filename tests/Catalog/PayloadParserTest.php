<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Catalog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Skymoonsun\TranslationBundle\Catalog\PayloadParser;

final class PayloadParserTest extends TestCase
{
    private const MESSAGES = [
        'tr' => ['demo.not_found' => 'Kayıt bulunamadı'],
        'en' => ['demo.not_found' => 'Record not found'],
    ];

    private const ENVELOPE = [
        'version' => 1700000000, 'generated_at' => '2023-11-14T22:13:20Z',
        'platform' => 'BACKEND', 'project' => 'demo',
        'projects' => ['BACKEND' => ['demo' => self::MESSAGES]],
    ];

    public function testParsesPublishedEnvelope(): void
    {
        $payload = $this->parser()->parse(self::ENVELOPE, 'cdn');

        self::assertNotNull($payload);
        self::assertSame('Record not found', $payload->messages['en']['demo.not_found']);
        self::assertSame(1700000000, $payload->version);
        self::assertSame('cdn', $payload->source);
    }

    public function testScopeFallsBackToConfiguredProject(): void
    {
        $payload = $this->parser()->parse(['projects' => ['BACKEND' => ['demo' => self::MESSAGES]]], 'redis');

        self::assertNotNull($payload);
        self::assertSame(self::MESSAGES, $payload->messages);
    }

    public function testEnvelopeNamesItsOwnScope(): void
    {
        $other = ['tr' => ['other.title' => 'Başka']];
        $payload = $this->parser()->parse([
            'platform' => 'BACKEND', 'project' => 'other',
            'projects' => ['BACKEND' => ['demo' => self::MESSAGES, 'other' => $other]],
        ], 'cdn');

        self::assertNotNull($payload);
        self::assertSame($other, $payload->messages);
    }

    public function testMissingScopeIsRejected(): void
    {
        $payload = $this->parser()->parse(['projects' => ['BACKEND' => ['other' => self::MESSAGES]]], 'cdn');

        self::assertNull($payload);
    }

    public function testVersionFromDigitString(): void
    {
        $parser = $this->parser();

        self::assertSame(42, $parser->parse(['version' => '42'] + self::ENVELOPE, 'cdn')?->version);
        self::assertNull($parser->parse(['version' => 'abc'] + self::ENVELOPE, 'cdn')?->version);
        self::assertNull($parser->parse(self::MESSAGES, 'redis')?->version);
        self::assertNotNull($parser->parse(['version' => 'abc'] + self::ENVELOPE, 'cdn'));
    }

    public function testBareMapKeepsOnlySupportedLocales(): void
    {
        $payload = $this->parser()->parse(self::MESSAGES + ['xx' => ['demo.not_found' => '?']], 'redis');

        self::assertNotNull($payload);
        self::assertSame(['tr', 'en'], array_keys($payload->messages));
    }

    public function testNonStringEntriesAreDropped(): void
    {
        $payload = $this->parser()->parse(['tr' => ['a.b' => 'ok', 'a.c' => ['x'], 5 => 'y']], 'redis');

        self::assertNotNull($payload);
        self::assertSame(['tr' => ['a.b' => 'ok']], $payload->messages);
    }

    #[DataProvider('garbage')]
    public function testGarbageIsRejected(mixed $data): void
    {
        self::assertNull($this->parser()->parse($data, 'cdn'));
    }

    public static function garbage(): array
    {
        return [['<html>'], [null], [42], [[]], [['projects' => 'nope']], [['projects' => []]], [['tr' => 'not-a-map']], [['tr' => []]]];
    }

    private function parser(): PayloadParser
    {
        return new PayloadParser('BACKEND/demo', ['tr', 'en']);
    }
}
