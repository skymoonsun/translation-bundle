<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Support;

use Psr\Cache\CacheItemInterface;

final class SpyItem implements CacheItemInterface
{
    public ?int $lifetime = null;

    public function __construct(
        private readonly string $key,
        private mixed $value,
        private readonly bool $hit,
    ) {
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function get(): mixed
    {
        return $this->value;
    }

    public function isHit(): bool
    {
        return $this->hit;
    }

    public function set(mixed $value): static
    {
        $this->value = $value;

        return $this;
    }

    public function expiresAt(?\DateTimeInterface $expiration): static
    {
        $this->lifetime = null === $expiration ? null : $expiration->getTimestamp() - time();

        return $this;
    }

    public function expiresAfter(int|\DateInterval|null $time): static
    {
        $this->lifetime = \is_int($time) ? $time : null;

        return $this;
    }
}
