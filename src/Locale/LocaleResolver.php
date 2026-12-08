<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Locale;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Picks the locale of a request from a configurable list of headers.
 */
final class LocaleResolver
{
    /**
     * @param list<string> $headers          header names, tried in this order
     * @param list<string> $supportedLocales
     */
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly array $headers,
        private readonly array $supportedLocales,
        private readonly string $defaultLocale,
    ) {
    }

    /**
     * Locale of the given request, or of the current request when none is given.
     */
    public function resolve(?Request $request = null): string
    {
        $request ??= $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return $this->defaultLocale;
        }

        foreach ($this->headers as $header) {
            $locale = $this->fromHeaderValue($request->headers->get($header));
            if (null !== $locale) {
                return $locale;
            }
        }

        return $this->defaultLocale;
    }

    /**
     * Best supported locale in an Accept-Language style value ("en-US,en;q=0.9,tr;q=0.8"),
     * or null when it names none. A bare locale ("tr") is the simplest such value.
     */
    public function fromHeaderValue(?string $value): ?string
    {
        if (null === $value) {
            return null;
        }

        $best = null;
        $bestQuality = 0.0;

        foreach (explode(',', $value) as $part) {
            $segments = explode(';', $part, 2);
            $locale = strtolower(explode('-', trim($segments[0]), 2)[0]);
            if (!\in_array($locale, $this->supportedLocales, true)) {
                continue;
            }

            $quality = 1.0;
            if (isset($segments[1]) && 1 === preg_match('/q\s*=\s*([0-9.]+)/i', $segments[1], $matches)) {
                $quality = (float) $matches[1];
            }

            // Strictly greater: the first listed locale wins a tie.
            if ($quality > $bestQuality) {
                $best = $locale;
                $bestQuality = $quality;
            }
        }

        return $best;
    }

    public function defaultLocale(): string
    {
        return $this->defaultLocale;
    }
}
