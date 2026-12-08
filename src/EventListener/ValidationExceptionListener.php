<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\EventListener;

use Skymoonsun\TranslationBundle\MessageTranslator;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Turns a failed request validation into the error envelope, with one
 * "Label: message" line per violation. It handles a 422 that carries a
 * ValidationFailedException: what #[MapRequestPayload] throws by default,
 * and #[MapQueryString] when given validationFailedStatusCode: 422 (its
 * default is 404, which is left to the HTTP listener).
 */
final class ValidationExceptionListener
{
    use ApiListenerTrait;

    public const CODE = 'VALIDATION_ERROR';

    /**
     * Symfony reports a wrongly typed request value with this fixed template,
     * before validation runs, so an application cannot give it a key of its own.
     */
    private const TYPE_MISMATCH_TEMPLATE = 'This value should be of type {{ type }}.';

    public function __construct(MessageTranslator $translator, string $apiPathPrefix)
    {
        $this->translator = $translator;
        $this->apiPathPrefix = $apiPathPrefix;
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof HttpExceptionInterface || 422 !== $exception->getStatusCode()) {
            return;
        }

        $failure = $exception->getPrevious();
        if (!$failure instanceof ValidationFailedException || !$this->isApiRequest($event)) {
            return;
        }

        $message = $this->text('common.validation_failed', [], 'Validation failed');

        $errors = [];
        foreach ($failure->getViolations() as $violation) {
            $label = $this->label((string) $violation->getPropertyPath());
            $text = $this->violationText($violation);
            $errors[] = '' === $label ? $text : $label.': '.$text;
        }

        $event->setResponse(ApiErrorResponse::create(
            $message,
            [] === $errors ? [$message] : $errors,
            self::CODE,
            422,
            $exception->getHeaders(),
        ));
    }

    private function violationText(ConstraintViolationInterface $violation): string
    {
        $template = (string) $violation->getMessageTemplate();

        if (self::TYPE_MISMATCH_TEMPLATE === $template) {
            return $this->text('validation.invalid_type', $violation->getParameters(), $template);
        }

        if (MessageTranslator::isKey($template)) {
            return $this->text($template, $violation->getParameters());
        }

        return (string) $violation->getMessage();
    }

    /**
     * "items[0].startTime" becomes the labels of "items" and "start_time"
     * joined with " / "; a segment without a label stands for itself.
     */
    private function label(string $propertyPath): string
    {
        $segments = preg_split('/[\.\[\]]+/', $propertyPath, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $named = array_filter($segments, static fn (string $segment): bool => !ctype_digit($segment));
        if ([] === $named) {
            return $propertyPath;
        }

        $labels = [];
        foreach ($named as $segment) {
            $snake = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $segment));
            $labels[] = $this->text('validation.field.'.$snake, [], $segment);
        }

        return implode(' / ', $labels);
    }
}
