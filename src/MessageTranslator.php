<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle;

use Skymoonsun\TranslationBundle\Catalog\Catalog;
use Skymoonsun\TranslationBundle\Locale\LocaleResolver;

/**
 * Resolves message keys ("demo.not_found") to text in the locale of the
 * current request. This is the service applications inject.
 *
 * A key resolves to the first of: the message in the requested locale, the
 * message in the default locale, the given default, the key itself.
 */
class MessageTranslator
{
    private const KEY_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/D';

    public function __construct(
        private readonly Catalog $catalog,
        private readonly LocaleResolver $locales,
    ) {
    }

    /**
     * Translates a key; may load the messages first, which can mean network I/O.
     *
     * @param array<string, mixed> $parameters placeholder => value, replaced verbatim: ['{max}' => 50]
     * @param string|null          $default    returned (with parameters applied) when the key is unknown
     * @param string|null          $locale     a locale or an Accept-Language style value; null means the current request's
     */
    public function trans(string $key, array $parameters = [], ?string $default = null, ?string $locale = null): string
    {
        return $this->resolve($this->catalog->messages(), $key, $parameters, $default, $locale);
    }

    /**
     * Same as trans() but never performs network I/O: it only uses what is
     * already in memory, in the cache pool or in the local files. Meant for
     * error paths, where a slow source must not delay the response.
     *
     * @param array<string, mixed> $parameters
     */
    public function transCached(string $key, array $parameters = [], ?string $default = null, ?string $locale = null): string
    {
        return $this->resolve($this->catalog->messages(false), $key, $parameters, $default, $locale);
    }

    /**
     * Translates text that looks like a key and returns anything else untouched,
     * so plain sentences and keys can be mixed while an application migrates.
     *
     * @param array<string, mixed> $parameters
     */
    public function transIfKey(string $text, array $parameters = [], ?string $locale = null): string
    {
        return self::isKey($text) ? $this->trans($text, $parameters, null, $locale) : $text;
    }

    /**
     * Passes every string value through transIfKey(); array keys are kept and
     * non-string values are left as they are.
     *
     * @param array<array-key, mixed> $messages
     *
     * @return array<array-key, mixed>
     */
    public function transAll(array $messages, ?string $locale = null): array
    {
        foreach ($messages as $index => $message) {
            if (\is_string($message)) {
                $messages[$index] = $this->transIfKey($message, [], $locale);
            }
        }

        return $messages;
    }

    /**
     * Whether text has the shape of a message key: lowercase dot notation
     * with at least two segments.
     */
    public static function isKey(string $text): bool
    {
        return 1 === preg_match(self::KEY_PATTERN, $text);
    }

    /**
     * Locale of the current request.
     */
    public function locale(): string
    {
        return $this->locales->resolve();
    }

    /**
     * @param array<string, array<string, string>> $messages
     * @param array<string, mixed>                 $parameters
     */
    private function resolve(array $messages, string $key, array $parameters, ?string $default, ?string $locale): string
    {
        $fallbackLocale = $this->locales->defaultLocale();
        $locale = null === $locale
            ? $this->locales->resolve()
            : ($this->locales->fromHeaderValue($locale) ?? $fallbackLocale);

        $message = $messages[$locale][$key] ?? $messages[$fallbackLocale][$key] ?? $default ?? $key;
        if (!\is_string($message)) {
            $message = $default ?? $key;
        }

        $replacements = [];
        foreach ($parameters as $placeholder => $value) {
            if (\is_scalar($value) || $value instanceof \Stringable) {
                $replacements[(string) $placeholder] = (string) $value;
            }
        }

        return [] === $replacements ? $message : strtr($message, $replacements);
    }
}
