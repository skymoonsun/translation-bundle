<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\EventListener;

use Skymoonsun\TranslationBundle\EventListener\ValidationExceptionListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class ValidationExceptionListenerTest extends ListenerTestCase
{
    public function testLabelsAndTranslatesKeyMessages(): void
    {
        $event = $this->handle($this->violation('validation.not_blank', 'validation.not_blank', [], 'startTime'));

        self::assertSame(['Başlangıç zamanı: Bu alan boş bırakılamaz.'], self::body($event)['errors']);
    }

    public function testUnknownFieldUsesTheSegment(): void
    {
        $event = $this->handle($this->violation('validation.too_long', 'validation.too_long', ['{{ limit }}' => 255], 'title'));

        self::assertSame(['title: En fazla 255 karakter olabilir.'], self::body($event)['errors']);
    }

    public function testNestedPath(): void
    {
        $event = $this->handle($this->violation('validation.not_blank', 'validation.not_blank', [], 'items[0].startTime'));

        self::assertSame(['items / Başlangıç zamanı: Bu alan boş bırakılamaz.'], self::body($event)['errors']);
    }

    public function testNumericOnlyPathIsUsedAsIs(): void
    {
        $event = $this->handle($this->violation('validation.not_blank', 'validation.not_blank', [], '[0]'));

        self::assertSame(['[0]: Bu alan boş bırakılamaz.'], self::body($event)['errors']);
    }

    public function testTypeMismatchTemplateIsMapped(): void
    {
        $event = $this->handle($this->violation(
            'This value should be of type string.',
            'This value should be of type {{ type }}.',
            ['{{ type }}' => 'string'],
            'title',
        ));

        self::assertSame(['title: Tip geçersiz: string'], self::body($event)['errors']);
    }

    public function testTypeMismatchDefaultText(): void
    {
        $event = $this->handle(
            $this->violation('ignored', 'This value should be of type {{ type }}.', ['{{ type }}' => 'int'], 'count'),
            messages: [],
        );

        self::assertSame(['count: This value should be of type int.'], self::body($event)['errors']);
        self::assertSame('Validation failed', self::body($event)['message']);
    }

    public function testPlainMessageIsKeptWithoutPath(): void
    {
        $event = $this->handle($this->violation('This value is not valid.', 'This value is not valid.', [], ''));

        self::assertSame(['This value is not valid.'], self::body($event)['errors']);
    }

    public function testEnvelope(): void
    {
        $event = $this->handle($this->violation('validation.not_blank', 'validation.not_blank', [], 'startTime'));

        self::assertSame(422, $event->getResponse()?->getStatusCode());
        self::assertSame(['success', 'message', 'errors', 'code'], array_keys(self::body($event)));
        self::assertFalse(self::body($event)['success']);
        self::assertSame('VALIDATION_ERROR', self::body($event)['code']);
        self::assertSame('Doğrulama başarısız', self::body($event)['message']);
        self::assertSame(0, $this->cdn->calls);
    }

    public function testNoViolationsUsesMessageAsError(): void
    {
        $event = $this->handle();

        self::assertSame(['Doğrulama başarısız'], self::body($event)['errors']);
    }

    public function testIgnores422WithoutValidationFailure(): void
    {
        $event = $this->event(new HttpException(422, 'x'));

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    public function testIgnoresOtherStatusCodes(): void
    {
        $event = $this->event(new HttpException(400, 'x', new ValidationFailedException(new \stdClass(), new ConstraintViolationList())));

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    public function testIgnoresOtherPaths(): void
    {
        $event = $this->event($this->exception(), '/health');

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    /**
     * @param array<string, array<string, string>> $messages
     */
    private function handle(?ConstraintViolation $violation = null, array $messages = self::MESSAGES): ExceptionEvent
    {
        $event = $this->event($this->exception(...(null === $violation ? [] : [$violation])));

        $this->listener($messages)($event);

        return $event;
    }

    private function exception(ConstraintViolation ...$violations): HttpException
    {
        return new HttpException(422, 'x', new ValidationFailedException(new \stdClass(), new ConstraintViolationList($violations)));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function violation(string $message, string $template, array $parameters, string $path): ConstraintViolation
    {
        return new ConstraintViolation($message, $template, $parameters, null, $path, null);
    }

    /**
     * @param array<string, array<string, string>> $messages
     */
    private function listener(array $messages = self::MESSAGES): ValidationExceptionListener
    {
        return new ValidationExceptionListener($this->translator($messages), '/api/');
    }
}
