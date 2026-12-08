<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Catalog;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Skymoonsun\TranslationBundle\Source\SourceInterface;
use Skymoonsun\TranslationBundle\Source\SourceResult;

/**
 * Holds one project's messages.
 *
 * Messages come from the first source that has any, are kept in a PSR-6 pool
 * for other requests and in this object for the current one. While a copy is
 * in use, the version source is asked now and then whether a newer
 * publication exists, so a republish is picked up without waiting for the
 * pool entry to expire.
 *
 * Nothing in here throws: a failing source, pool or logger degrades to
 * "fewer translations", never to an exception in the caller.
 */
class Catalog
{
    private const KEY_PREFIX = 'remote_translation';

    /** After a load in which no source had messages, nobody tries again for this long. */
    private const FAILURE_RETRY_SECONDS = 30;

    private ?Payload $payload = null;
    private ?int $loadedAt = null;

    /** Last time this object compared itself with the pool, or tried the sources. */
    private ?int $syncedAt = null;

    /** @var array<string, array<string, string>>|null */
    private ?array $offlineMessages = null;

    /** Last time loading from the sources gave nothing, as far as this object knows. */
    private ?int $failedAt = null;

    private bool $poolFailureLogged = false;
    private readonly string $payloadKey;
    private readonly string $checkedAtKey;
    private readonly string $failedAtKey;

    /**
     * @param iterable<SourceInterface> $sources            tried in order; the first with messages wins
     * @param SourceInterface|null      $versionSource      polled for a newer version; null means never poll
     * @param SourceInterface           $offlineSource      read by the no-network path
     * @param string                    $project            "PLATFORM/project"; part of the pool keys
     * @param int                       $ttl                seconds a loaded payload is kept
     * @param int                       $versionPollSeconds minimum seconds between two version polls
     */
    public function __construct(
        private readonly iterable $sources,
        private readonly ?SourceInterface $versionSource,
        private readonly SourceInterface $offlineSource,
        private readonly CacheItemPoolInterface $cache,
        private readonly string $project,
        private readonly int $ttl,
        private readonly int $versionPollSeconds,
        private readonly ?LoggerInterface $logger = null,
    ) {
        // A ttl from the environment is only known now. Below 1 nothing would stay cached and every
        // request would load the payload again, so a wrong value fails loudly instead.
        if ($ttl < 1) {
            throw new \InvalidArgumentException(\sprintf('remote_translation cache.ttl must be at least 1 second, %d given.', $ttl));
        }

        // PSR-6 reserves {}()/\@: in keys, and a project name contains a slash.
        $hash = md5($project);
        $this->payloadKey = self::KEY_PREFIX.'.payload.'.$hash;
        $this->checkedAtKey = self::KEY_PREFIX.'.checked_at.'.$hash;
        $this->failedAtKey = self::KEY_PREFIX.'.failed_at.'.$hash;
    }

    /**
     * @param bool $allowNetwork false on error paths: only memory, the pool and the offline source are used
     *
     * @return array<string, array<string, string>> locale => key => message; empty when nothing could be loaded
     */
    public function messages(bool $allowNetwork = true): array
    {
        return $allowNetwork ? $this->online() : $this->offline();
    }

    /**
     * Drops the pool entries and the in-process copy, then loads from the sources again.
     */
    public function refresh(): void
    {
        $this->payload = null;
        $this->loadedAt = null;
        $this->offlineMessages = null;
        $this->failedAt = null;

        try {
            $this->cache->deleteItems([$this->payloadKey, $this->checkedAtKey, $this->failedAtKey]);
        } catch (\Throwable $e) {
            $this->poolFailed($e);
        }

        $now = $this->now();
        $this->syncedAt = $now;
        $this->loadFromSources($now);
    }

    /**
     * The payload this object currently serves, null before the first load.
     */
    public function current(): ?Payload
    {
        return $this->payload;
    }

    /**
     * Unix time at which the current payload was fetched from its source.
     */
    public function loadedAt(): ?int
    {
        return $this->loadedAt;
    }

    protected function now(): int
    {
        return time();
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function online(): array
    {
        $now = $this->now();

        // Within one interval the in-process state is final: one request does
        // not look at the pool again for every message it translates.
        if (null !== $this->syncedAt && $now - $this->syncedAt < max(1, $this->versionPollSeconds)) {
            return $this->payload?->messages ?? [];
        }
        $this->syncedAt = $now;

        $pooled = $this->readPool();
        if (null !== $pooled) {
            [$this->payload, $this->loadedAt] = $pooled;
        } elseif (null !== $this->payload && $now - (int) $this->loadedAt >= $this->ttl) {
            // The pool has nothing (expired, cleared or broken) and our own copy is too old.
            $this->payload = null;
            $this->loadedAt = null;
        }

        if (null !== $this->payload) {
            $this->adoptRepublished($now);
        } elseif (!$this->failedRecently($now)) {
            $this->loadFromSources($now);
        }

        return $this->payload?->messages ?? [];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function offline(): array
    {
        if (null !== $this->payload) {
            return $this->payload->messages;
        }

        if (null !== $this->offlineMessages) {
            return $this->offlineMessages;
        }

        $pooled = $this->readPool();
        if (null !== $pooled) {
            // $syncedAt stays untouched, so the next online call still runs its checks.
            [$this->payload, $this->loadedAt] = $pooled;

            return $this->payload->messages;
        }

        // Kept apart from $payload on purpose: the offline copy must never be
        // mistaken for a real load, neither here nor in the pool.
        $result = $this->load($this->offlineSource);
        $this->warnOnError($this->offlineSource, $result);

        return $this->offlineMessages = $result->payload?->messages ?? [];
    }

    private function loadFromSources(int $now): void
    {
        foreach ($this->sources as $source) {
            $result = $this->load($source);

            if (null !== $result->payload) {
                $this->failedAt = null;
                $this->adopt($result->payload, $now);

                return;
            }

            $this->warnOnError($source, $result);
        }

        $this->rememberFailure($now);
        $this->log('error', 'no source returned messages for project "{project}"; keys are returned untranslated, next attempt in {retry} seconds', [
            'retry' => self::FAILURE_RETRY_SECONDS,
        ]);
    }

    /**
     * Whether a load found nothing a moment ago, in this process or in another
     * one sharing the pool. Without this, every request of an outage would
     * wait for the same timeouts again.
     */
    private function failedRecently(int $now): bool
    {
        if (null === $this->failedAt) {
            try {
                $item = $this->cache->getItem($this->failedAtKey);
                $failedAt = $item->isHit() ? $item->get() : null;
                $this->failedAt = \is_int($failedAt) ? $failedAt : null;
            } catch (\Throwable $e) {
                $this->poolFailed($e);
            }
        }

        return null !== $this->failedAt && $now - $this->failedAt < self::FAILURE_RETRY_SECONDS;
    }

    private function rememberFailure(int $now): void
    {
        $this->failedAt = $now;

        try {
            $item = $this->cache->getItem($this->failedAtKey);
            $item->set($now);
            $item->expiresAfter(self::FAILURE_RETRY_SECONDS);
            $this->cache->save($item);
        } catch (\Throwable $e) {
            $this->poolFailed($e);
        }
    }

    private function adoptRepublished(int $now): void
    {
        if (null === $this->versionSource || null === $this->payload || !$this->claimVersionPoll($now)) {
            return;
        }

        $result = $this->load($this->versionSource);
        $this->warnOnError($this->versionSource, $result);

        $published = $result->payload;
        if (null === $published || null === $published->version || $published->version === $this->payload->version) {
            return;
        }

        $previous = $this->payload->version;
        $this->adopt($published, $now);
        $this->log('info', 'adopted republished messages for project "{project}": version {previous} -> {version}', [
            'previous' => $previous ?? 'none',
            'version' => $published->version,
        ]);
    }

    private function adopt(Payload $payload, int $now): void
    {
        $this->payload = $payload;
        $this->loadedAt = $now;

        try {
            $item = $this->cache->getItem($this->payloadKey);
            // A plain array, so an entry survives a change of the Payload class.
            $item->set([
                'messages' => $payload->messages,
                'version' => $payload->version,
                'source' => $payload->source,
                'loaded_at' => $now,
            ]);
            $item->expiresAfter($this->ttl);
            $this->cache->save($item);
        } catch (\Throwable $e) {
            $this->poolFailed($e);
        }
    }

    /**
     * @return array{0: Payload, 1: int}|null payload and the time it was fetched
     */
    private function readPool(): ?array
    {
        try {
            $item = $this->cache->getItem($this->payloadKey);
            $value = $item->isHit() ? $item->get() : null;
        } catch (\Throwable $e) {
            $this->poolFailed($e);

            return null;
        }

        if (!\is_array($value) || !\is_array($value['messages'] ?? null) || [] === $value['messages']) {
            return null;
        }

        return [
            new Payload(
                $value['messages'],
                \is_int($value['version'] ?? null) ? $value['version'] : null,
                \is_string($value['source'] ?? null) ? $value['source'] : 'cache',
            ),
            \is_int($value['loaded_at'] ?? null) ? $value['loaded_at'] : $this->now(),
        ];
    }

    /**
     * True when a version poll is due; the poll then counts as done for every
     * process sharing the pool. The marker lives in the pool because a
     * PHP-FPM worker forgets everything else between two requests.
     */
    private function claimVersionPoll(int $now): bool
    {
        try {
            $item = $this->cache->getItem($this->checkedAtKey);
            $checkedAt = $item->isHit() ? $item->get() : null;
            if (\is_int($checkedAt) && $now - $checkedAt < $this->versionPollSeconds) {
                return false;
            }

            $item->set($now);
            $item->expiresAfter(max(1, $this->versionPollSeconds) * 10);
            $this->cache->save($item);
        } catch (\Throwable $e) {
            $this->poolFailed($e);
        }

        return true;
    }

    private function load(SourceInterface $source): SourceResult
    {
        try {
            return $source->load();
        } catch (\Throwable $e) {
            return SourceResult::error($e->getMessage());
        }
    }

    private function warnOnError(SourceInterface $source, SourceResult $result): void
    {
        if (SourceResult::ERROR !== $result->state) {
            return;
        }

        try {
            $name = $source->name();
        } catch (\Throwable) {
            $name = $source::class;
        }

        $this->log('warning', 'source "{source}" failed for project "{project}": {detail}', [
            'source' => $name,
            'detail' => $result->detail,
        ]);
    }

    private function poolFailed(\Throwable $e): void
    {
        if ($this->poolFailureLogged) {
            return;
        }

        $this->poolFailureLogged = true;
        $this->log('warning', 'the cache pool failed for project "{project}", messages are loaded without it: {detail}', [
            'detail' => $e->getMessage(),
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        try {
            $this->logger?->log($level, 'remote_translation: '.$message, $context + ['project' => $this->project]);
        } catch (\Throwable) {
            // A broken log handler must not take the translations down with it.
        }
    }
}
