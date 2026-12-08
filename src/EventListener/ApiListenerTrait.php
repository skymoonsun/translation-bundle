<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\EventListener;

use Skymoonsun\TranslationBundle\MessageTranslator;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

/**
 * @internal
 */
trait ApiListenerTrait
{
    private readonly MessageTranslator $translator;
    private readonly string $apiPathPrefix;

    /**
     * Whether the failed request is one this bundle answers for.
     */
    private function isApiRequest(ExceptionEvent $event): bool
    {
        return str_starts_with($event->getRequest()->getPathInfo(), $this->apiPathPrefix);
    }

    /**
     * Looks a key up without network I/O. Never throws: this runs while an
     * error is already being handled.
     *
     * @param array<string, mixed> $parameters
     */
    private function text(string $key, array $parameters = [], ?string $default = null): string
    {
        try {
            return $this->translator->transCached($key, $parameters, $default);
        } catch (\Throwable) {
            return $default ?? $key;
        }
    }
}
