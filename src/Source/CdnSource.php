<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Source;

use Skymoonsun\TranslationBundle\Catalog\PayloadParser;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches the published translations file over HTTP:
 * <base>/<namespace>/translations/<PLATFORM>/<project>/translations.json
 */
final class CdnSource implements SourceInterface
{
    private readonly string $baseUrl;
    private readonly string $namespace;

    /**
     * @param string|null $baseUrl   blank or null disables the source
     * @param string|null $namespace optional path prefix, e.g. an environment name
     * @param string      $project   "PLATFORM/project"
     * @param float       $timeout   seconds, for both idle time and the whole request
     */
    public function __construct(
        private readonly ?HttpClientInterface $httpClient,
        private readonly PayloadParser $parser,
        ?string $baseUrl,
        ?string $namespace,
        private readonly string $project,
        private readonly float $timeout,
    ) {
        // Null is what "%env(default::NAME)%" resolves to when NAME is not set.
        $this->baseUrl = trim($baseUrl ?? '');
        $this->namespace = trim($namespace ?? '');
    }

    public function name(): string
    {
        return 'cdn';
    }

    public function url(): string
    {
        $segments = [rtrim($this->baseUrl, '/')];
        foreach ([$this->namespace, 'translations', $this->project, 'translations.json'] as $segment) {
            $segment = trim($segment, '/');
            if ('' !== $segment) {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }

    public function load(): SourceResult
    {
        // Decided here and not at wiring time: the value usually comes from an env var.
        if ('' === $this->baseUrl) {
            return SourceResult::disabled();
        }

        if (null === $this->httpClient) {
            return SourceResult::error('no HTTP client service is available (is symfony/http-client installed?)');
        }

        try {
            $data = $this->httpClient->request('GET', $this->url(), [
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout,
            ])->toArray();
        } catch (\Throwable $e) {
            return SourceResult::error($e->getMessage());
        }

        $payload = $this->parser->parse($data, $this->name());
        if (null === $payload) {
            return SourceResult::empty('no messages for '.$this->project.' at '.$this->url());
        }

        return SourceResult::ok($payload);
    }
}
