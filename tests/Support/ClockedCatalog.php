<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Support;

use Skymoonsun\TranslationBundle\Catalog\Catalog;

/**
 * A Catalog whose clock only moves when a test moves it.
 */
final class ClockedCatalog extends Catalog
{
    public int $time = 1_700_000_000;

    protected function now(): int
    {
        return $this->time;
    }
}
