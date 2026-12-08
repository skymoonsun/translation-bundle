<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Support;

use Psr\Log\AbstractLogger;

/**
 * Keeps every record, with {placeholders} already replaced from the context.
 */
final class MemoryLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $replacements = [];
        foreach ($context as $key => $value) {
            if (\is_scalar($value) || $value instanceof \Stringable) {
                $replacements['{'.$key.'}'] = (string) $value;
            }
        }

        $this->records[] = ['level' => (string) $level, 'message' => strtr((string) $message, $replacements)];
    }

    public function has(string $level, string $needle = ''): bool
    {
        foreach ($this->records as $record) {
            if ($record['level'] === $level && ('' === $needle || str_contains($record['message'], $needle))) {
                return true;
            }
        }

        return false;
    }
}
