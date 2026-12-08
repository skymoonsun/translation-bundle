<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Source;

use PHPUnit\Framework\TestCase;
use Skymoonsun\TranslationBundle\Catalog\PayloadParser;
use Skymoonsun\TranslationBundle\Source\CdnSource;
use Skymoonsun\TranslationBundle\Source\SourceResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class CdnSourceTest extends TestCase
{
    private const URL = 'https://cdn.example.com/stage/translations/BACKEND/demo/translations.json';

    private const ENVELOPE = [
        'version' => 1700000000, 'generated_at' => '2023-11-14T22:13:20Z',
        'platform' => 'BACKEND', 'project' => 'demo',
        'projects' => ['BACKEND' => ['demo' => [
            'tr' => ['demo.not_found' => 'Kayıt bulunamadı'],
            'en' => ['demo.not_found' => 'Record not found'],
        ]]],
    ];

    public function testUrl(): void
    {
        self::assertSame(self::URL, $this->source(new MockHttpClient())->url());
        self::assertSame(
            'https://cdn.example.com/translations/BACKEND/demo/translations.json',
            $this->source(new MockHttpClient(), namespace: '')->url(),
        );
    }

    public function testEmptyBaseUrlDisablesWithoutARequest(): void
    {
        $client = new MockHttpClient();

        $result = $this->source($client, baseUrl: '')->load();

        self::assertSame(SourceResult::DISABLED, $result->state);
        self::assertSame(0, $client->getRequestsCount());
    }

    public function testLoadsEnvelope(): void
    {
        $client = new MockHttpClient(new MockResponse(json_encode(self::ENVELOPE)));

        $result = $this->source($client)->load();

        self::assertSame(SourceResult::OK, $result->state);
        self::assertNotNull($result->payload);
        self::assertSame('cdn', $result->payload->source);
        self::assertSame(1700000000, $result->payload->version);
        self::assertSame('Record not found', $result->payload->messages['en']['demo.not_found']);
    }

    public function testRequestUsesTimeout(): void
    {
        $seen = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = ['method' => $method, 'url' => $url, 'timeout' => $options['timeout'], 'max_duration' => $options['max_duration']];

            return new MockResponse(json_encode(self::ENVELOPE));
        });

        $this->source($client)->load();

        self::assertSame(['method' => 'GET', 'url' => self::URL, 'timeout' => 5.0, 'max_duration' => 5.0], $seen);
    }

    public function testForbiddenResponseIsAnError(): void
    {
        $client = new MockHttpClient(new MockResponse('<Error><Code>AccessDenied</Code></Error>', ['http_code' => 403]));

        $result = $this->source($client)->load();

        self::assertSame(SourceResult::ERROR, $result->state);
        self::assertNull($result->payload);
        self::assertNotSame('', $result->detail);
    }

    public function testNonJsonBodyIsAnError(): void
    {
        $client = new MockHttpClient(new MockResponse('<html>oops</html>'));

        self::assertSame(SourceResult::ERROR, $this->source($client)->load()->state);
    }

    public function testEnvelopeWithoutMessagesIsEmpty(): void
    {
        $client = new MockHttpClient(new MockResponse('{"projects":{}}'));

        self::assertSame(SourceResult::EMPTY, $this->source($client)->load()->state);
    }

    public function testMissingClientIsAnError(): void
    {
        self::assertSame(SourceResult::ERROR, $this->source(null)->load()->state);
    }

    public function testNameIsCdn(): void
    {
        self::assertSame('cdn', $this->source(null)->name());
    }

    private function source(
        ?HttpClientInterface $client,
        string $baseUrl = 'https://cdn.example.com/',
        string $namespace = 'stage',
    ): CdnSource {
        return new CdnSource($client, new PayloadParser('BACKEND/demo', ['tr', 'en']), $baseUrl, $namespace, 'BACKEND/demo', 5.0);
    }
}
