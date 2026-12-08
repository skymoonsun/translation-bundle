<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Skymoonsun\TranslationBundle\Catalog\Catalog;
use Skymoonsun\TranslationBundle\Catalog\Payload;
use Skymoonsun\TranslationBundle\Locale\LocaleResolver;
use Skymoonsun\TranslationBundle\MessageTranslator;
use Skymoonsun\TranslationBundle\Source\SourceResult;
use Skymoonsun\TranslationBundle\Tests\Support\FakeSource;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class MessageTranslatorTest extends TestCase
{
    private const MESSAGES = [
        'tr' => ['demo.not_found' => 'Kayıt bulunamadı', 'demo.max' => 'En fazla {max} adet', 'demo.only_tr' => 'Sadece TR'],
        'en' => ['demo.not_found' => 'Record not found', 'demo.max' => 'At most {max} items'],
    ];

    public function testUsesRequestLocale(): void
    {
        self::assertSame('Record not found', $this->translator('en')->trans('demo.not_found'));
    }

    public function testDefaultLocaleWithoutRequest(): void
    {
        self::assertSame('Kayıt bulunamadı', $this->translator()->trans('demo.not_found'));
    }

    public function testFallsBackToDefaultLocale(): void
    {
        self::assertSame('Sadece TR', $this->translator('en')->trans('demo.only_tr'));
    }

    public function testMissingKeyReturnsTheKey(): void
    {
        self::assertSame('demo.missing', $this->translator()->trans('demo.missing'));
    }

    public function testMissingKeyReturnsDefault(): void
    {
        self::assertSame('Fallback', $this->translator()->trans('demo.missing', [], 'Fallback'));
    }

    public function testParameters(): void
    {
        $translator = $this->translator();

        self::assertSame('En fazla 50 adet', $translator->trans('demo.max', ['{max}' => 50]));
        self::assertSame('Up to 50', $translator->trans('demo.missing', ['{max}' => 50], 'Up to {max}'));
        self::assertSame('En fazla {max} adet', $translator->trans('demo.max', ['{max}' => ['not', 'scalar']]));
    }

    public function testExplicitLocale(): void
    {
        $translator = $this->translator();

        self::assertSame('Record not found', $translator->trans('demo.not_found', [], null, 'en-US,en;q=0.9'));
        self::assertSame('Kayıt bulunamadı', $translator->trans('demo.not_found', [], null, 'de'));
    }

    public function testLocale(): void
    {
        self::assertSame('en', $this->translator('en')->locale());
        self::assertSame('tr', $this->translator()->locale());
    }

    #[DataProvider('keys')]
    public function testIsKey(string $text, bool $expected): void
    {
        self::assertSame($expected, MessageTranslator::isKey($text));
    }

    public static function keys(): array
    {
        return [
            ['demo.not_found', true], ['a.b.c_d1', true], ['report.pdf', true],
            ['Demo.not_found', false], ['demo', false], ['demo.', false], ['.demo', false],
            ['Record not found.', false], ['', false], ["demo.not_found\n", false],
        ];
    }

    public function testTransIfKeyLeavesSentencesAlone(): void
    {
        self::assertSame('Plain {max} sentence.', $this->translator()->transIfKey('Plain {max} sentence.', ['{max}' => 5]));
    }

    public function testTransIfKeyTranslatesKeys(): void
    {
        $translator = $this->translator();

        self::assertSame('Kayıt bulunamadı', $translator->transIfKey('demo.not_found'));
        self::assertSame('At most 3 items', $translator->transIfKey('demo.max', ['{max}' => 3], 'en'));
    }

    public function testTransIfKeyLeavesUnknownKeyLookalikesAlone(): void
    {
        self::assertSame('report.pdf', $this->translator()->transIfKey('report.pdf'));
    }

    public function testTransAll(): void
    {
        self::assertSame(
            [0 => 'Kayıt bulunamadı', 'field' => 'En fazla {max} adet', 'n' => 5, 1 => 'Plain'],
            $this->translator()->transAll(['demo.not_found', 'field' => 'demo.max', 'n' => 5, 'Plain']),
        );
    }

    public function testTransCachedNeverLoadsFromNetworkSources(): void
    {
        $cdn = new FakeSource('cdn', self::ok('cdn', ['tr' => ['demo.not_found' => 'from the network']]));
        $catalog = new Catalog([$cdn], null, new FakeSource('local', self::ok('local', self::MESSAGES)), new ArrayAdapter(), 'BACKEND/demo', 3600, 10);
        $translator = new MessageTranslator($catalog, $this->resolver(null));

        self::assertSame('Kayıt bulunamadı', $translator->transCached('demo.not_found'));
        self::assertSame('At most 2 items', $translator->transCached('demo.max', ['{max}' => 2], null, 'en'));
        self::assertSame('Fallback', $translator->transCached('demo.missing', [], 'Fallback'));
        self::assertSame(0, $cdn->calls);
    }

    private function translator(?string $lang = null): MessageTranslator
    {
        $catalog = new Catalog(
            [new FakeSource('cdn', self::ok('cdn', self::MESSAGES))],
            null,
            new FakeSource('local', SourceResult::empty()),
            new ArrayAdapter(),
            'BACKEND/demo',
            3600,
            10,
        );

        return new MessageTranslator($catalog, $this->resolver($lang));
    }

    private function resolver(?string $lang): LocaleResolver
    {
        $stack = new RequestStack();
        if (null !== $lang) {
            $request = Request::create('/api/ok');
            $request->headers->set('lang', $lang);
            $stack->push($request);
        }

        return new LocaleResolver($stack, ['lang'], ['tr', 'en'], 'tr');
    }

    /**
     * @param array<string, array<string, string>> $messages
     */
    private static function ok(string $source, array $messages): SourceResult
    {
        return SourceResult::ok(new Payload($messages, 1, $source));
    }
}
