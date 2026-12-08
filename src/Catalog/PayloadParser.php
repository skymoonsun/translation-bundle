<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Catalog;

/**
 * Turns decoded JSON into a Payload. Two shapes are accepted:
 *
 *  - the published envelope: {"version": 1, "platform": "P", "project": "x",
 *    "projects": {"P": {"x": {"tr": {...}, "en": {...}}}}}
 *  - a bare locale map: {"tr": {...}, "en": {...}}
 *
 * Anything else yields null; this never throws on malformed input.
 */
final class PayloadParser
{
    private readonly string $platform;
    private readonly string $project;

    /**
     * @param string       $project          "PLATFORM/project"
     * @param list<string> $supportedLocales
     */
    public function __construct(string $project, private readonly array $supportedLocales)
    {
        [$this->platform, $this->project] = array_pad(explode('/', $project, 2), 2, '');
    }

    public function parse(mixed $data, string $source): ?Payload
    {
        if (!\is_array($data)) {
            return null;
        }

        if (\is_array($data['projects'] ?? null)) {
            // The envelope names its own scope; the configured one is the fallback.
            $platform = $this->nonEmptyString($data['platform'] ?? null) ?? $this->platform;
            $project = $this->nonEmptyString($data['project'] ?? null) ?? $this->project;

            $scope = $data['projects'][$platform] ?? null;
            $locales = \is_array($scope) ? ($scope[$project] ?? null) : null;
        } else {
            $locales = array_intersect_key($data, array_flip($this->supportedLocales));
        }

        if (!\is_array($locales)) {
            return null;
        }

        $messages = [];
        foreach ($locales as $locale => $entries) {
            if (!\is_string($locale) || !\is_array($entries)) {
                continue;
            }

            $clean = [];
            foreach ($entries as $key => $message) {
                if (\is_string($key) && \is_string($message)) {
                    $clean[$key] = $message;
                }
            }

            if ([] !== $clean) {
                $messages[$locale] = $clean;
            }
        }

        if ([] === $messages) {
            return null;
        }

        return new Payload($messages, $this->version($data['version'] ?? null), $source);
    }

    private function version(mixed $value): ?int
    {
        if (\is_int($value)) {
            return $value;
        }

        if (\is_string($value) && '' !== $value && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }

    private function nonEmptyString(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
