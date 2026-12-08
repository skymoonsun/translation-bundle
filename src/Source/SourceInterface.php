<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Source;

/**
 * One place translations can be loaded from.
 */
interface SourceInterface
{
    /**
     * Short name used in logs, in the status command and as Payload::$source.
     */
    public function name(): string;

    /**
     * Must not throw: every failure is reported through the result's state.
     */
    public function load(): SourceResult;
}
