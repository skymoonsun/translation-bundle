<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Skymoonsun\TranslationBundle\Catalog\Catalog;
use Skymoonsun\TranslationBundle\EventListener\ExceptionListener;
use Skymoonsun\TranslationBundle\EventListener\HttpExceptionListener;
use Skymoonsun\TranslationBundle\EventListener\ValidationExceptionListener;
use Skymoonsun\TranslationBundle\MessageTranslator;
use Skymoonsun\TranslationBundle\Source\CdnSource;
use Skymoonsun\TranslationBundle\Source\RedisSource;
use Skymoonsun\TranslationBundle\Tests\Support\MemoryLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class BundleTest extends TestCase
{
    private const LISTENERS = [
        ValidationExceptionListener::class => -16,
        HttpExceptionListener::class => -32,
        ExceptionListener::class => -64,
    ];

    private const ALL_LISTENERS_ON = ['listeners' => ['validation' => true, 'http_exception' => true, 'exception' => true]];

    private const ENV_NAMES = ['TEST_CDN_URL', 'TEST_REDIS_URL', 'TEST_REDIS_KEY', 'TEST_CACHE_TTL'];

    /** @var list<TestKernel> */
    private array $kernels = [];

    public static function setUpBeforeClass(): void
    {
        // Compiled containers of an earlier run would hide changes to the wiring.
        (new Filesystem())->remove(TestKernel::workDir());
    }

    protected function tearDown(): void
    {
        foreach ($this->kernels as $kernel) {
            $kernel->shutdown();
        }
        $this->kernels = [];

        foreach (self::ENV_NAMES as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    public function testDefaultConfigRegistersNoExceptionListeners(): void
    {
        $kernel = $this->kernel();

        self::assertSame([], $this->bundleListenerPriorities($kernel));

        $response = $kernel->handle(Request::create('/api/boom'));

        self::assertSame(500, $response->getStatusCode());
        self::assertNull(self::envelope($response));
    }

    public function testEnabledListenersRenderTheEnvelopeAndKeepFrameworkLogging(): void
    {
        $kernel = $this->kernel(self::ALL_LISTENERS_ON);

        $response = $kernel->handle(Request::create('/api/boom'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(
            ['success' => false, 'message' => 'Sunucu hatası', 'errors' => ['Sunucu hatası'], 'code' => 'INTERNAL_SERVER_ERROR'],
            json_decode((string) $response->getContent(), true),
        );
        self::assertTrue($this->logger($kernel)->has('critical', 'Uncaught PHP Exception RuntimeException'));
    }

    public function testListenerPriorities(): void
    {
        self::assertSame(self::LISTENERS, $this->bundleListenerPriorities($this->kernel(self::ALL_LISTENERS_ON)));
    }

    public function testListenersCanBeEnabledOneByOne(): void
    {
        $kernel = $this->kernel(['listeners' => ['http_exception' => true]]);

        self::assertSame([HttpExceptionListener::class => -32], $this->bundleListenerPriorities($kernel));
    }

    public function testListenersLeaveOtherPathsAlone(): void
    {
        $response = $this->kernel(self::ALL_LISTENERS_ON)->handle(Request::create('/health/boom'));

        self::assertSame(500, $response->getStatusCode());
        self::assertNull(self::envelope($response));
    }

    public function testUnknownRouteIsTranslated(): void
    {
        $response = $this->kernel(self::ALL_LISTENERS_ON)->handle(self::request('/api/nope', 'en'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            ['success' => false, 'message' => 'No such endpoint', 'errors' => ['No such endpoint'], 'code' => 'HTTP_ERROR'],
            self::envelope($response),
        );
    }

    public function testWrongMethodIsReportedAsNotAllowed(): void
    {
        $response = $this->kernel(self::ALL_LISTENERS_ON)->handle(Request::create('/api/ok', 'POST'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('Method not allowed', self::envelope($response)['message'] ?? null);
        self::assertSame('GET', $response->headers->get('Allow'));
    }

    /**
     * The kernel turns a request it cannot read into a 400 HTTP exception
     * before any listener runs, so this is the HTTP listener's case.
     */
    public function testUnreadableRequestIsAClientError(): void
    {
        $response = $this->kernel(self::ALL_LISTENERS_ON)->handle(Request::create('/api/unreadable'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['success' => false, 'message' => 'Could not decode request body.', 'errors' => ['Could not decode request body.'], 'code' => 'HTTP_ERROR'],
            self::envelope($response),
        );
    }

    public function testTraitIsAutowiredIntoControllers(): void
    {
        $kernel = $this->kernel();

        self::assertSame('Record not found', $kernel->handle(self::request('/api/ok', 'en'))->getContent());
        self::assertSame('Kayıt bulunamadı', $kernel->handle(Request::create('/api/ok'))->getContent());
        self::assertInstanceOf(MessageTranslator::class, $kernel->getContainer()->get(MessageTranslator::class));
    }

    public function testEnvPlaceholdersDisableSourcesAtRuntime(): void
    {
        foreach (self::ENV_NAMES as $name) {
            $_ENV[$name] = '';
        }

        $kernel = $this->kernel([
            'cdn' => ['base_url' => '%env(TEST_CDN_URL)%'],
            'redis' => ['url' => '%env(TEST_REDIS_URL)%', 'key' => '%env(TEST_REDIS_KEY)%'],
        ]);

        self::assertSame('Kayıt bulunamadı', $kernel->handle(Request::create('/api/ok'))->getContent());
        self::assertSame(0, $this->httpClient($kernel)->getRequestsCount());
        self::assertSame('disabled', $kernel->getContainer()->get(CdnSource::class)->load()->state);
        self::assertSame('disabled', $kernel->getContainer()->get(RedisSource::class)->load()->state);
        // A switched-off source is not worth a log line.
        self::assertSame([], array_values(array_filter(
            $this->logger($kernel)->records,
            static fn (array $record): bool => str_contains($record['message'], 'remote_translation'),
        )));
    }

    /**
     * "%env(default::NAME)%" resolves to null, not to an empty string, when NAME is not set.
     */
    public function testUnsetEnvValuesWithNullDefaultDisableSourcesToo(): void
    {
        $kernel = $this->kernel([
            'cdn' => ['base_url' => '%env(default::TEST_CDN_URL)%', 'namespace' => '%env(default::TEST_CDN_URL)%'],
            'redis' => ['url' => '%env(default::TEST_REDIS_URL)%', 'key' => '%env(default::TEST_REDIS_KEY)%'],
        ]);

        self::assertSame('Kayıt bulunamadı', $kernel->handle(Request::create('/api/ok'))->getContent());
        self::assertSame('disabled', $kernel->getContainer()->get(CdnSource::class)->load()->state);
        self::assertSame('disabled', $kernel->getContainer()->get(RedisSource::class)->load()->state);
    }

    public function testNullConfigValuesAreTreatedAsEmpty(): void
    {
        $kernel = $this->kernel([
            'cdn' => ['base_url' => null, 'namespace' => null],
            'redis' => ['url' => null, 'key' => null],
        ]);

        self::assertSame('Kayıt bulunamadı', $kernel->handle(Request::create('/api/ok'))->getContent());
    }

    public function testCdnSourceIsWiredToTheHttpClient(): void
    {
        $kernel = $this->kernel(['cdn' => ['base_url' => 'https://cdn.example.com', 'namespace' => 'stage']]);

        $requested = [];
        $this->httpClient($kernel)->setResponseFactory(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $method.' '.$url;

            return new MockResponse(json_encode([
                'version' => 3,
                'projects' => ['BACKEND' => ['demo' => ['tr' => ['demo.not_found' => 'Published text']]]],
            ]));
        });

        self::assertSame('Published text', $kernel->handle(Request::create('/api/ok'))->getContent());
        self::assertSame('Published text', $kernel->handle(Request::create('/api/ok'))->getContent());
        self::assertSame(['GET https://cdn.example.com/stage/translations/BACKEND/demo/translations.json'], $requested);
    }

    public function testUnreachableRedisFallsBackToLocalFiles(): void
    {
        $kernel = $this->kernel(['redis' => ['url' => 'redis://127.0.0.1:1', 'key' => 'translations:demo']]);

        self::assertSame('Kayıt bulunamadı', $kernel->handle(Request::create('/api/ok'))->getContent());
        self::assertTrue($this->logger($kernel)->has('warning', 'source "redis" failed'));
    }

    public function testCommandIsRegistered(): void
    {
        $application = new Application($this->kernel());

        self::assertTrue($application->has('remote-translation:status'));

        $tester = new CommandTester($application->find('remote-translation:status'));

        self::assertSame(0, $tester->execute([]));
        self::assertMatchesRegularExpression('/cdn\s.*disabled/i', $tester->getDisplay());
        self::assertMatchesRegularExpression('/redis\s.*disabled/i', $tester->getDisplay());
        self::assertMatchesRegularExpression('/local\s.*ok/i', $tester->getDisplay());
    }

    public function testCacheTtlCanComeFromAnIntEnvValue(): void
    {
        $_ENV['TEST_CACHE_TTL'] = '120';

        $kernel = $this->kernel(['cache' => ['pool' => 'test.spy_pool', 'ttl' => '%env(int:TEST_CACHE_TTL)%']]);
        $kernel->handle(Request::create('/api/ok'));

        $lifetimes = $kernel->getContainer()->get('test.spy_pool')->lifetimes;
        $payload = array_filter($lifetimes, static fn (string $key): bool => str_contains($key, '.payload.'), \ARRAY_FILTER_USE_KEY);
        self::assertSame([120], array_values($payload));
    }

    public function testEnvCacheTtlBelowOneFailsWhenTheCatalogIsBuilt(): void
    {
        $_ENV['TEST_CACHE_TTL'] = '0';

        $kernel = $this->kernel(['cache' => ['ttl' => '%env(int:TEST_CACHE_TTL)%']]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cache.ttl');

        $kernel->getContainer()->get(Catalog::class);
    }

    public function testRejectsCacheTtlBelowOne(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('remote_translation.cache.ttl');

        $this->kernel(['cache' => ['ttl' => 0]]);
    }

    public function testRejectsProjectWithoutPlatform(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->kernel(['project' => 'demo']);
    }

    public function testRejectsLocalPathWithoutPlaceholder(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->kernel(['local' => ['path' => '/tmp/messages.json']]);
    }

    public function testRejectsDefaultLocaleOutsideSupported(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->kernel(['default_locale' => 'de']);
    }

    /**
     * @param array<string, mixed> $config merged over the base config of these tests
     */
    private function kernel(array $config = []): TestKernel
    {
        $kernel = new TestKernel(array_replace_recursive([
            'project' => 'BACKEND/demo',
            'locale_headers' => ['lang'],
            'local' => ['path' => __DIR__.'/fixtures/translations/{locale}.json'],
        ], $config));
        $this->kernels[] = $kernel;
        $kernel->boot();

        return $kernel;
    }

    /**
     * Priorities of the bundle's listeners on kernel.exception, keyed by class, in dispatch order.
     *
     * @return array<class-string, int>
     */
    private function bundleListenerPriorities(TestKernel $kernel): array
    {
        $dispatcher = $kernel->getContainer()->get('event_dispatcher');

        $priorities = [];
        foreach ($dispatcher->getListeners('kernel.exception') as $listener) {
            if (\is_array($listener) && \is_object($listener[0]) && isset(self::LISTENERS[$listener[0]::class])) {
                $priorities[$listener[0]::class] = $dispatcher->getListenerPriority('kernel.exception', $listener);
            }
        }

        return $priorities;
    }

    private function logger(TestKernel $kernel): MemoryLogger
    {
        return $kernel->getContainer()->get('logger');
    }

    private function httpClient(TestKernel $kernel): MockHttpClient
    {
        return $kernel->getContainer()->get('http_client');
    }

    private static function request(string $path, string $lang): Request
    {
        $request = Request::create($path);
        $request->headers->set('lang', $lang);

        return $request;
    }

    /**
     * The decoded body when it is the bundle's error envelope, null otherwise.
     *
     * @return array<string, mixed>|null
     */
    private static function envelope(Response $response): ?array
    {
        $data = json_decode((string) $response->getContent(), true);

        return \is_array($data) && isset($data['code'], $data['errors']) ? $data : null;
    }
}
