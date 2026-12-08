<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Source;

use Skymoonsun\TranslationBundle\Catalog\PayloadParser;
use Skymoonsun\TranslationBundle\Redis\RedisReader;

/**
 * Reads the published translations from one Redis key holding JSON.
 */
final class RedisSource implements SourceInterface
{
    private readonly string $key;

    /**
     * @param string|null $key blank or null disables the source
     */
    public function __construct(
        private readonly RedisReader $redis,
        private readonly PayloadParser $parser,
        ?string $key,
    ) {
        // Null is what "%env(default::NAME)%" resolves to when NAME is not set.
        $this->key = trim($key ?? '');
    }

    public function name(): string
    {
        return 'redis';
    }

    public function load(): SourceResult
    {
        // Decided here and not at wiring time: both values usually come from env vars.
        if (!$this->redis->isConfigured() || '' === $this->key) {
            return SourceResult::disabled();
        }

        try {
            $raw = $this->redis->get($this->key);
        } catch (\Throwable $e) {
            return SourceResult::error($e->getMessage());
        }

        if (null === $raw || '' === $raw) {
            return SourceResult::empty('key "'.$this->key.'" does not exist');
        }

        $data = json_decode($raw, true);
        if (!\is_array($data)) {
            return SourceResult::error('key "'.$this->key.'" does not hold a JSON object');
        }

        $payload = $this->parser->parse($data, $this->name());
        if (null === $payload) {
            return SourceResult::empty('key "'.$this->key.'" holds no messages for the project');
        }

        return SourceResult::ok($payload);
    }
}
