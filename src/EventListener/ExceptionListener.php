<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\EventListener;

use Skymoonsun\TranslationBundle\MessageTranslator;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Last resort for everything that is not an HTTP exception: answers with a
 * generic 500 and never shows the real message to the client. Stays out of
 * the way in debug mode, where the framework's error page is more useful.
 */
final class ExceptionListener
{
    use ApiListenerTrait;

    public const CODE = 'INTERNAL_SERVER_ERROR';

    public function __construct(MessageTranslator $translator, string $apiPathPrefix, private readonly bool $debug)
    {
        $this->translator = $translator;
        $this->apiPathPrefix = $apiPathPrefix;
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if ($this->debug || $exception instanceof HttpExceptionInterface || !$this->isApiRequest($event)) {
            return;
        }

        // A request the framework could not read (malformed JSON body, untrusted
        // host...) is the client's fault; the framework itself answers these with 400.
        if ($exception instanceof RequestExceptionInterface) {
            $message = $this->text('common.error', [], 'An error occurred');
            $event->setResponse(ApiErrorResponse::create($message, [$message], HttpExceptionListener::CODE, 400));

            return;
        }

        $message = $this->text('common.internal_server_error', [], 'Internal server error');
        $event->setResponse(ApiErrorResponse::create($message, [$message], self::CODE, 500));
    }
}
