<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Source;

use Skymoonsun\TranslationBundle\Catalog\Payload;

/**
 * Reads one flat JSON file ({"some.key": "message"}) per locale from disk.
 * This is the offline fallback, so it is never disabled.
 */
final class LocalFileSource implements SourceInterface
{
    /**
     * @param string       $pathPattern      file path containing the "{locale}" placeholder
     * @param list<string> $supportedLocales
     */
    public function __construct(
        private readonly string $pathPattern,
        private readonly array $supportedLocales,
    ) {
    }

    public function name(): string
    {
        return 'local';
    }

    public function load(): SourceResult
    {
        $messages = [];
        $failures = [];

        foreach ($this->supportedLocales as $locale) {
            $path = str_replace('{locale}', $locale, $this->pathPattern);
            if (!is_file($path)) {
                continue;
            }

            $content = @file_get_contents($path);
            $decoded = false === $content ? null : json_decode($content, true);
            if (!\is_array($decoded)) {
                $failures[] = $path;
                continue;
            }

            $clean = [];
            foreach ($decoded as $key => $message) {
                if (\is_string($key) && \is_string($message)) {
                    $clean[$key] = $message;
                }
            }

            if ([] !== $clean) {
                $messages[$locale] = $clean;
            }
        }

        if ([] !== $messages) {
            return SourceResult::ok(new Payload($messages, null, $this->name()));
        }

        if ([] !== $failures) {
            return SourceResult::error('unreadable or invalid JSON: '.implode(', ', $failures));
        }

        return SourceResult::empty('no translation files match '.$this->pathPattern);
    }
}
