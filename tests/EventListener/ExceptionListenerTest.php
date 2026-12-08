<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\EventListener;

use Skymoonsun\TranslationBundle\EventListener\ExceptionListener;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ExceptionListenerTest extends ListenerTestCase
{
    public function testHidesTheRealMessage(): void
    {
        $event = $this->event(new \RuntimeException('SQLSTATE[42P01] secret'));

        $this->listener()($event);

        $response = $event->getResponse();
        self::assertSame(500, $response?->getStatusCode());
        self::assertStringNotContainsString('SQLSTATE', (string) $response?->getContent());
        self::assertSame(
            ['success' => false, 'message' => 'Sunucu hatası', 'errors' => ['Sunucu hatası'], 'code' => 'INTERNAL_SERVER_ERROR'],
            self::body($event),
        );
        self::assertSame(0, $this->cdn->calls);
    }

    public function testDefaultTextWhenKeyIsMissing(): void
    {
        $event = $this->event(new \RuntimeException('boom'));

        $this->listener(messages: [])($event);

        self::assertSame('Internal server error', self::body($event)['message']);
    }

    public function testHandlesErrors(): void
    {
        $event = $this->event(new \TypeError('strlen(): Argument #1 must be of type string'));

        $this->listener()($event);

        self::assertSame(500, $event->getResponse()?->getStatusCode());
    }

    public function testMalformedRequestIsAClientError(): void
    {
        $event = $this->event(new BadRequestException('Request body contains invalid JSON'));

        $this->listener()($event);

        self::assertSame(400, $event->getResponse()?->getStatusCode());
        self::assertSame(
            ['success' => false, 'message' => 'An error occurred', 'errors' => ['An error occurred'], 'code' => 'HTTP_ERROR'],
            self::body($event),
        );
    }

    public function testSkippedInDebug(): void
    {
        $event = $this->event(new \RuntimeException('boom'));

        $this->listener(debug: true)($event);

        self::assertNull($event->getResponse());
    }

    public function testSkipsHttpExceptions(): void
    {
        $event = $this->event(new NotFoundHttpException('demo.not_found'));

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    public function testIgnoresOtherPaths(): void
    {
        $event = $this->event(new \RuntimeException('boom'), '/health');

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    /**
     * @param array<string, array<string, string>> $messages
     */
    private function listener(bool $debug = false, array $messages = self::MESSAGES): ExceptionListener
    {
        return new ExceptionListener($this->translator($messages), '/api/', $debug);
    }
}
