<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Catalog;

/**
 * One project's messages as loaded from a single source.
 */
final class Payload
{
    /**
     * @param array<string, array<string, string>> $messages locale => key => message
     * @param int|null                             $version  version stamp of the publication, when the source carries one
     * @param string                               $source   name of the source the messages came from
     */
    public function __construct(
        public readonly array $messages,
        public readonly ?int $version,
        public readonly string $source,
    ) {
    }
}
