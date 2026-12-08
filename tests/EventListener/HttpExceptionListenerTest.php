<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\EventListener;

use Skymoonsun\TranslationBundle\EventListener\HttpExceptionListener;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

final class HttpExceptionListenerTest extends ListenerTestCase
{
    public function testIgnoresOtherPaths(): void
    {
        $event = $this->event(new NotFoundHttpException('demo.not_found'), '/health');

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    public function testIgnoresNonHttpExceptions(): void
    {
        $event = $this->event(new \RuntimeException('demo.not_found'));

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    public function testTranslatesKeyMessage(): void
    {
        $event = $this->event(new NotFoundHttpException('demo.not_found'), lang: 'en');

        $this->listener()($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            '{"success":false,"message":"Record not found","errors":["Record not found"],"code":"HTTP_ERROR"}',
            $response->getContent(),
        );
    }

    public function testUsesDefaultLocaleWithoutHeader(): void
    {
        $event = $this->event(new NotFoundHttpException('demo.not_found'));

        $this->listener()($event);

        self::assertSame('Kayıt bulunamadı', self::body($event)['message']);
    }

    public function testPassesPlainSentenceThrough(): void
    {
        $event = $this->event(new BadRequestHttpException('Plain sentence.'));

        $this->listener()($event);

        self::assertSame(400, $event->getResponse()?->getStatusCode());
        self::assertSame('Plain sentence.', self::body($event)['message']);
        self::assertSame(['Plain sentence.'], self::body($event)['errors']);
    }

    public function testEmptyMessageUsesCommonError(): void
    {
        $event = $this->event(new HttpException(400));

        $this->listener()($event);

        self::assertSame('An error occurred', self::body($event)['message']);
    }

    public function testRouterNotFound(): void
    {
        $event = $this->event(new NotFoundHttpException(
            'No route found for "GET https://example.com/api/x"',
            new ResourceNotFoundException(),
        ));

        $this->listener()($event);

        self::assertSame(404, $event->getResponse()?->getStatusCode());
        self::assertSame('Route not found', self::body($event)['message']);
    }

    public function testRouterMethodNotAllowed(): void
    {
        $event = $this->event(new MethodNotAllowedHttpException(
            ['POST'],
            'No route found for "GET https://example.com/api/x": Method Not Allowed (Allow: POST)',
            new MethodNotAllowedException(['POST']),
        ));

        $this->listener()($event);

        $response = $event->getResponse();
        self::assertSame(405, $response?->getStatusCode());
        self::assertSame('POST', $response?->headers->get('Allow'));
        self::assertSame('Method not allowed', self::body($event)['message']);
    }

    public function testKeepsHeaders(): void
    {
        $event = $this->event(new HttpException(429, 'demo.not_found', null, ['Retry-After' => '30']));

        $this->listener()($event);

        self::assertSame(429, $event->getResponse()?->getStatusCode());
        self::assertSame('30', $event->getResponse()?->headers->get('Retry-After'));
    }

    public function testInvalidUtf8MessageStillGivesAResponse(): void
    {
        $event = $this->event(new BadRequestHttpException("Bad byte \xB1 in input"));

        $this->listener()($event);

        self::assertSame(400, $event->getResponse()?->getStatusCode());
        self::assertStringStartsWith('Bad byte ', self::body($event)['message']);
    }

    public function testDoesNotLoadFromNetworkSources(): void
    {
        $event = $this->event(new NotFoundHttpException('demo.not_found'));

        $this->listener()($event);

        self::assertNotNull($event->getResponse());
        self::assertSame(0, $this->cdn->calls);
    }

    private function listener(): HttpExceptionListener
    {
        return new HttpExceptionListener($this->translator(), '/api/');
    }
}
