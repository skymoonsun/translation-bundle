<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Functional;

use Skymoonsun\TranslationBundle\RemoteTranslationBundle;
use Skymoonsun\TranslationBundle\Tests\Support\MemoryLogger;
use Skymoonsun\TranslationBundle\Tests\Support\SpyPool;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A minimal application around the bundle. Every distinct bundle config gets
 * its own environment name and cache directory, so two kernels in one process
 * never share a compiled container.
 */
final class TestKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    private readonly string $hash;

    /**
     * @param array<string, mixed> $bundleConfig the "remote_translation" configuration
     */
    public function __construct(private readonly array $bundleConfig)
    {
        $this->hash = md5(serialize($bundleConfig));

        parent::__construct('test_'.$this->hash, false);
    }

    public static function workDir(): string
    {
        return sys_get_temp_dir().'/remote_translation_tests';
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new RemoteTranslationBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return self::workDir().'/'.$this->hash.'/cache';
    }

    public function getLogDir(): string
    {
        return self::workDir().'/'.$this->hash.'/log';
    }

    /**
     * Makes the bundle's services readable from the test: unused private
     * services would otherwise be inlined or removed.
     */
    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (str_starts_with($id, 'Skymoonsun\\TranslationBundle\\')) {
                $definition->setPublic(true);
            }
        }
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'router' => ['utf8' => true],
            // Replaced below by a client that records what the bundle asks for.
            'http_client' => ['enabled' => false],
            // In memory, so nothing survives from one kernel or one run to the next.
            'cache' => ['app' => 'cache.adapter.array'],
        ]);
        $container->extension('remote_translation', $this->bundleConfig);

        $services = $container->services();
        $services->set('logger', MemoryLogger::class)->public();
        $services->set('http_client', MockHttpClient::class)->public();
        // A pool that records each entry's lifetime; select it with cache.pool: 'test.spy_pool'.
        $services->set('test.spy_pool', SpyPool::class)->public();
        $services->set(TestController::class)
            ->autowire()
            ->autoconfigure()
            ->public()
            ->tag('controller.service_arguments');
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('ok', '/api/ok')->controller([TestController::class, 'ok'])->methods(['GET']);
        $routes->add('boom', '/api/boom')->controller([TestController::class, 'boom'])->methods(['GET']);
        $routes->add('unreadable', '/api/unreadable')->controller([TestController::class, 'unreadable'])->methods(['GET']);
        $routes->add('outside', '/health/boom')->controller([TestController::class, 'outside'])->methods(['GET']);
    }
}
