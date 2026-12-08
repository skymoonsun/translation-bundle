<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\EventListener;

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
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Shared setup: a translator on a cold pool whose messages live in the local
 * (offline) source, and a network source that must never be called.
 */
abstract class ListenerTestCase extends TestCase
{
    protected const MESSAGES = [
        'tr' => [
            'demo.not_found' => 'Kayıt bulunamadı',
            'common.validation_failed' => 'Doğrulama başarısız',
            'common.internal_server_error' => 'Sunucu hatası',
            'validation.not_blank' => 'Bu alan boş bırakılamaz.',
            'validation.too_long' => 'En fazla {{ limit }} karakter olabilir.',
            'validation.invalid_type' => 'Tip geçersiz: {{ type }}',
            'validation.field.start_time' => 'Başlangıç zamanı',
        ],
        'en' => ['demo.not_found' => 'Record not found'],
    ];

    protected RequestStack $stack;
    protected FakeSource $cdn;

    protected function setUp(): void
    {
        $this->stack = new RequestStack();
        $this->cdn = new FakeSource('cdn', SourceResult::ok(new Payload(['tr' => ['demo.not_found' => 'from the network']], 1, 'cdn')));
    }

    /**
     * @param array<string, array<string, string>> $messages
     */
    protected function translator(array $messages = self::MESSAGES): MessageTranslator
    {
        $local = [] === $messages ? SourceResult::empty() : SourceResult::ok(new Payload($messages, null, 'local'));
        $catalog = new Catalog([$this->cdn], null, new FakeSource('local', $local), new ArrayAdapter(), 'BACKEND/demo', 3600, 10);

        return new MessageTranslator($catalog, new LocaleResolver($this->stack, ['lang'], ['tr', 'en'], 'tr'));
    }

    /**
     * An exception event for a request that is also the current one on the stack.
     */
    protected function event(\Throwable $exception, string $path = '/api/items', ?string $lang = null): ExceptionEvent
    {
        $request = Request::create($path);
        if (null !== $lang) {
            $request->headers->set('lang', $lang);
        }
        $this->stack->push($request);

        return new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $exception);
    }

    /**
     * Decoded body: JsonResponse escapes non-ASCII characters, so texts are compared after decoding.
     *
     * @return array{success: bool, message: string, errors: list<string>, code: string}
     */
    protected static function body(ExceptionEvent $event): array
    {
        $response = $event->getResponse();
        self::assertNotNull($response, 'The listener did not set a response.');

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
