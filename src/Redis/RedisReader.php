<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Redis;

use Psr\Log\LoggerInterface;

/**
 * Reads single keys from Redis through Predis, which is an optional
 * dependency: Predis classes are only referenced inside method bodies so
 * this class loads without the package.
 */
class RedisReader
{
    private const CONNECTION_ID = 'remote_translation';
    private const TIMEOUT = 0.5;

    private ?object $client = null;
    private bool $failureLogged = false;

    private readonly string $url;

    /**
     * @param string|null $url        e.g. "redis://:password@host:6379"; blank or null means "not configured"
     * @param bool        $cluster    treat the URL as the seed node of a Redis Cluster
     * @param bool        $persistent reuse the connection across requests of the same PHP worker
     */
    public function __construct(
        ?string $url,
        private readonly bool $cluster,
        private readonly bool $persistent,
        private readonly ?LoggerInterface $logger = null,
    ) {
        // Null is what "%env(default::NAME)%" resolves to when NAME is not set.
        $this->url = trim($url ?? '');
    }

    public function isConfigured(): bool
    {
        return '' !== $this->url;
    }

    /**
     * @return string|null the value, or null when the key does not exist
     *
     * @throws \Throwable when Redis is not configured, not installed or not reachable
     */
    public function get(string $key): ?string
    {
        $value = $this->client()->get($key);

        return null === $value ? null : (string) $value;
    }

    /**
     * Arguments for new \Predis\Client(...), or null for a URL that cannot be used.
     *
     * Credentials are repeated in the "parameters" option because a cluster
     * client opens connections to nodes it discovers, and those only get the
     * shared parameters, never the seed URL.
     *
     * @return array{0: string|list<string>, 1: array<string, mixed>}|null
     */
    public static function buildArguments(string $url, bool $cluster, bool $persistent): ?array
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $parameters = [];
        if ('' !== ($parts['user'] ?? '')) {
            $parameters['username'] = rawurldecode($parts['user']);
        }
        if ('' !== ($parts['pass'] ?? '')) {
            $parameters['password'] = rawurldecode($parts['pass']);
        }
        $parameters['persistent'] = $persistent;
        $parameters['conn_uid'] = self::CONNECTION_ID;
        $parameters['timeout'] = self::TIMEOUT;
        $parameters['read_write_timeout'] = self::TIMEOUT;

        if ($cluster) {
            return [[$url], ['cluster' => 'redis', 'parameters' => $parameters]];
        }

        return [$url, ['parameters' => $parameters]];
    }

    private function client(): object
    {
        if (null !== $this->client) {
            return $this->client;
        }

        if (!$this->isConfigured()) {
            throw new \RuntimeException('No Redis URL is configured.');
        }

        if (!class_exists(\Predis\Client::class)) {
            throw new \RuntimeException('The Redis source needs the "predis/predis" package.');
        }

        // The URL itself is never put into a message: it may carry a password.
        $arguments = self::buildArguments($this->url, $this->cluster, $this->persistent);
        if (null === $arguments) {
            throw new \RuntimeException('The configured Redis URL is not a valid URL.');
        }

        try {
            $client = new \Predis\Client(...$arguments);

            // Fail fast instead of walking the whole cluster when it is down.
            $connection = $client->getConnection();
            if ($connection instanceof \Predis\Connection\Cluster\RedisCluster) {
                $connection->setRetryLimit(1);
            }
        } catch (\Throwable $e) {
            if (!$this->failureLogged) {
                $this->failureLogged = true;
                $this->logger?->warning('remote_translation: the Redis client could not be created: {error}', [
                    'error' => $e->getMessage(),
                ]);
            }

            throw $e;
        }

        return $this->client = $client;
    }
}
