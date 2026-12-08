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

    /** URL scheme => Predis connection scheme. */
    private const SCHEMES = ['redis' => 'tcp', 'tcp' => 'tcp', 'rediss' => 'tls', 'tls' => 'tls'];

    private ?object $client = null;
    private bool $failureLogged = false;

    private readonly string $url;

    /**
     * @param string|null $url        "redis://user:password@host:6379" (or rediss://, tcp://, tls://), with user
     *                                and password percent-encoded; blank or null means "not configured"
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
        try {
            $value = $this->client()->get($key);
        } catch (\Throwable $e) {
            // A cluster client forgets a node it could not reach and never tries
            // it again, so a client that failed is not kept: the next read starts
            // from a fresh one. Matters for workers that live for hours.
            $this->client = null;

            throw $e;
        }

        return null === $value ? null : (string) $value;
    }

    /**
     * Arguments for new \Predis\Client(...), or null for a URL that cannot be used.
     *
     * The URL is taken apart here and handed over as plain parameters, never
     * as a string. A cluster client opens connections to nodes it discovers,
     * and those only get the shared "parameters" option; building the seed
     * from the same values keeps scheme and credentials identical on every
     * connection.
     *
     * @return array{0: array<string, mixed>|list<array<string, mixed>>, 1: array<string, mixed>}|null
     */
    public static function buildArguments(?string $url, bool $cluster, bool $persistent): ?array
    {
        $parts = parse_url(trim($url ?? ''));
        if (!\is_array($parts)) {
            return null;
        }

        $scheme = self::SCHEMES[strtolower($parts['scheme'] ?? '')] ?? null;
        $host = trim($parts['host'] ?? '', '[]');
        if (null === $scheme || '' === $host) {
            return null;
        }

        $shared = ['scheme' => $scheme];
        if ('' !== ($parts['user'] ?? '')) {
            $shared['username'] = rawurldecode($parts['user']);
        }
        if ('' !== ($parts['pass'] ?? '')) {
            $shared['password'] = rawurldecode($parts['pass']);
        }
        $shared['persistent'] = $persistent;
        $shared['conn_uid'] = self::CONNECTION_ID;
        $shared['timeout'] = self::TIMEOUT;
        $shared['read_write_timeout'] = self::TIMEOUT;

        $seed = ['host' => $host, 'port' => $parts['port'] ?? 6379] + $shared;

        if ($cluster) {
            return [[$seed], ['cluster' => 'redis', 'parameters' => $shared]];
        }

        if (1 === preg_match('#^/(\d+)$#', $parts['path'] ?? '', $matches)) {
            $seed['database'] = (int) $matches[1];
        }

        return [$seed, []];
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
            throw new \RuntimeException('The configured Redis URL cannot be used: expected redis://, rediss://, tcp:// or tls:// followed by a host.');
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
