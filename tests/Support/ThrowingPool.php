<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Support;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * A cache pool on a broken backend: every operation fails.
 */
final class ThrowingPool implements CacheItemPoolInterface
{
    public function getItem(string $key): CacheItemInterface
    {
        throw $this->failure();
    }

    public function getItems(array $keys = []): iterable
    {
        throw $this->failure();
    }

    public function hasItem(string $key): bool
    {
        throw $this->failure();
    }

    public function clear(): bool
    {
        throw $this->failure();
    }

    public function deleteItem(string $key): bool
    {
        throw $this->failure();
    }

    public function deleteItems(array $keys): bool
    {
        throw $this->failure();
    }

    public function save(CacheItemInterface $item): bool
    {
        throw $this->failure();
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        throw $this->failure();
    }

    public function commit(): bool
    {
        throw $this->failure();
    }

    private function failure(): \RuntimeException
    {
        return new \RuntimeException('cache backend is read-only');
    }
}
