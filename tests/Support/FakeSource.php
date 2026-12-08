<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Support;

use Skymoonsun\TranslationBundle\Source\SourceInterface;
use Skymoonsun\TranslationBundle\Source\SourceResult;

/**
 * Returns the given results in order and keeps repeating the last one.
 */
final class FakeSource implements SourceInterface
{
    public int $calls = 0;

    /** @var list<SourceResult> */
    private array $results;
    private bool $throws = false;

    public function __construct(private readonly string $name, SourceResult ...$results)
    {
        $this->results = array_values($results);
    }

    public static function throwing(string $name): self
    {
        $source = new self($name);
        $source->throws = true;

        return $source;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function load(): SourceResult
    {
        ++$this->calls;

        if ($this->throws) {
            throw new \RuntimeException('source exploded');
        }

        if ([] === $this->results) {
            return SourceResult::empty();
        }

        return $this->results[min($this->calls, \count($this->results)) - 1];
    }
}
