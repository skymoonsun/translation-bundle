<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\EventListener;

use Skymoonsun\TranslationBundle\MessageTranslator;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

/**
 * Turns HTTP exceptions into the error envelope. A message that is a key is
 * translated; a plain sentence is passed through unchanged.
 */
final class HttpExceptionListener
{
    use ApiListenerTrait;

    public const CODE = 'HTTP_ERROR';

    public function __construct(MessageTranslator $translator, string $apiPathPrefix)
    {
        $this->translator = $translator;
        $this->apiPathPrefix = $apiPathPrefix;
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof HttpExceptionInterface || !$this->isApiRequest($event)) {
            return;
        }

        $message = $this->message($exception);

        $event->setResponse(ApiErrorResponse::create(
            $message,
            [$message],
            self::CODE,
            $exception->getStatusCode(),
            $exception->getHeaders(),
        ));
    }

    private function message(HttpExceptionInterface $exception): string
    {
        // The router's own messages ('No route found for "GET https://..."') are neither keys nor empty.
        $previous = $exception->getPrevious();
        if ($previous instanceof ResourceNotFoundException) {
            return $this->text('common.route_not_found', [], 'Route not found');
        }
        if ($previous instanceof MethodNotAllowedException) {
            return $this->text('common.method_not_allowed', [], 'Method not allowed');
        }

        $message = trim($exception->getMessage());
        if ('' === $message) {
            return $this->text('common.error', [], 'An error occurred');
        }

        return MessageTranslator::isKey($message) ? $this->text($message) : $message;
    }
}
