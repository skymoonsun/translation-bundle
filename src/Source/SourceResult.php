<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Source;

use Skymoonsun\TranslationBundle\Catalog\Payload;

/**
 * Outcome of asking one source for translations.
 */
final class SourceResult
{
    /** Switched off by configuration. */
    public const DISABLED = 'disabled';
    /** A payload is present. */
    public const OK = 'ok';
    /** Reachable, but nothing usable was there (missing key, missing files, no messages). */
    public const EMPTY = 'empty';
    /** Unreachable or unreadable. */
    public const ERROR = 'error';

    private function __construct(
        public readonly string $state,
        public readonly ?Payload $payload,
        public readonly string $detail,
    ) {
    }

    public static function ok(Payload $payload): self
    {
        return new self(self::OK, $payload, '');
    }

    public static function disabled(): self
    {
        return new self(self::DISABLED, null, '');
    }

    public static function empty(string $detail = ''): self
    {
        return new self(self::EMPTY, null, $detail);
    }

    public static function error(string $detail): self
    {
        return new self(self::ERROR, null, $detail);
    }
}
