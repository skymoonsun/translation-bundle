<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Controller;

use PHPUnit\Framework\TestCase;
use Skymoonsun\TranslationBundle\Catalog\Catalog;
use Skymoonsun\TranslationBundle\Catalog\Payload;
use Skymoonsun\TranslationBundle\Controller\TranslatesMessages;
use Skymoonsun\TranslationBundle\Locale\LocaleResolver;
use Skymoonsun\TranslationBundle\MessageTranslator;
use Skymoonsun\TranslationBundle\Source\SourceResult;
use Skymoonsun\TranslationBundle\Tests\Support\FakeSource;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\Attribute\Required;

final class TranslatesMessagesTest extends TestCase
{
    public function testWithoutTranslatorReturnsInput(): void
    {
        $controller = $this->controller();

        self::assertSame('demo.not_found', $controller->callTranslate('demo.not_found'));
        self::assertSame(['demo.not_found'], $controller->callTranslateAll(['demo.not_found']));
    }

    public function testTranslates(): void
    {
        $controller = $this->controller();
        $controller->setMessageTranslator($this->translator());

        self::assertSame('Kayıt bulunamadı', $controller->callTranslate('demo.not_found'));
        self::assertSame('En fazla 5 adet', $controller->callTranslate('demo.max', ['{max}' => 5]));
        self::assertSame(['Kayıt bulunamadı'], $controller->callTranslateAll(['demo.not_found']));
    }

    public function testTranslatorFailureReturnsInput(): void
    {
        $translator = $this->createStub(MessageTranslator::class);
        $translator->method('transIfKey')->willThrowException(new \RuntimeException('boom'));
        $translator->method('transAll')->willThrowException(new \RuntimeException('boom'));

        $controller = $this->controller();
        $controller->setMessageTranslator($translator);

        self::assertSame('demo.not_found', $controller->callTranslate('demo.not_found'));
        self::assertSame(['demo.not_found'], $controller->callTranslateAll(['demo.not_found']));
    }

    public function testSetterIsMarkedRequired(): void
    {
        $method = new \ReflectionMethod($this->controller(), 'setMessageTranslator');

        self::assertNotEmpty($method->getAttributes(Required::class));
    }

    private function controller(): object
    {
        return new class {
            use TranslatesMessages;

            public function callTranslate(string $message, array $parameters = []): string
            {
                return $this->translate($message, $parameters);
            }

            public function callTranslateAll(array $messages): array
            {
                return $this->translateAll($messages);
            }
        };
    }

    private function translator(): MessageTranslator
    {
        $messages = ['tr' => ['demo.not_found' => 'Kayıt bulunamadı', 'demo.max' => 'En fazla {max} adet']];
        $catalog = new Catalog(
            [new FakeSource('cdn', SourceResult::ok(new Payload($messages, 1, 'cdn')))],
            null,
            new FakeSource('local', SourceResult::empty()),
            new ArrayAdapter(),
            'BACKEND/demo',
            3600,
            10,
        );

        return new MessageTranslator($catalog, new LocaleResolver(new RequestStack(), ['lang'], ['tr', 'en'], 'tr'));
    }
}
