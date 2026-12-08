<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle;

use Skymoonsun\TranslationBundle\Catalog\Catalog;
use Skymoonsun\TranslationBundle\Catalog\PayloadParser;
use Skymoonsun\TranslationBundle\Command\StatusCommand;
use Skymoonsun\TranslationBundle\EventListener\ExceptionListener;
use Skymoonsun\TranslationBundle\EventListener\HttpExceptionListener;
use Skymoonsun\TranslationBundle\EventListener\ValidationExceptionListener;
use Skymoonsun\TranslationBundle\Locale\LocaleResolver;
use Skymoonsun\TranslationBundle\Redis\RedisReader;
use Skymoonsun\TranslationBundle\Source\CdnSource;
use Skymoonsun\TranslationBundle\Source\LocalFileSource;
use Skymoonsun\TranslationBundle\Source\RedisSource;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Configured under "remote_translation". Applications inject MessageTranslator;
 * everything else registered here is plumbing.
 */
final class RemoteTranslationBundle extends AbstractBundle
{
    private const VALIDATION_LISTENER_PRIORITY = -16;
    private const HTTP_LISTENER_PRIORITY = -32;
    private const GENERIC_LISTENER_PRIORITY = -64;

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('project')
                    ->info('The published project to read, as "PLATFORM/project".')
                    ->isRequired()
                    ->cannotBeEmpty()
                    ->validate()
                        ->ifTrue(static fn (mixed $value): bool => !\is_string($value) || 1 !== preg_match('#^[^/]+/[^/]+$#', $value))
                        ->thenInvalid('"project" must have the form "PLATFORM/project", got %s.')
                    ->end()
                ->end()
                ->scalarNode('default_locale')
                    ->info('Used when a request names no supported locale, and as the fallback for missing messages.')
                    ->defaultValue('tr')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('supported_locales')
                    ->beforeNormalization()->castToArray()->end()
                    ->requiresAtLeastOneElement()
                    ->defaultValue(['tr', 'en'])
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
                ->arrayNode('locale_headers')
                    ->info('Request headers that may carry the locale, tried in this order.')
                    ->beforeNormalization()->castToArray()->end()
                    ->defaultValue(['lang', 'Accept-Language'])
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
                ->scalarNode('api_path_prefix')
                    ->info('The exception listeners only answer requests whose path starts with this; empty means every path.')
                    ->beforeNormalization()->ifNull()->then(static fn (): string => '')->end()
                    ->defaultValue('/api/')
                ->end()
                ->arrayNode('cache')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('pool')->defaultValue('cache.app')->cannotBeEmpty()->end()
                        // No min(1) here: older Symfony versions check an "%env(int:...)%" value against
                        // a sample 0 and would reject it. A literal value is checked in loadExtension(),
                        // a value from the environment when the catalog is built.
                        ->integerNode('ttl')
                            ->info('Seconds a loaded payload is kept; at least 1. An "%env(int:NAME)%" value works too.')
                            ->defaultValue(3600)
                        ->end()
                        ->integerNode('version_poll_seconds')
                            ->info('Minimum seconds between two checks for a republished version in Redis.')
                            ->defaultValue(10)
                            ->min(0)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('cdn')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('base_url')->info('Empty disables the CDN source.')->defaultValue('')->end()
                        ->scalarNode('namespace')->info('Optional path prefix, e.g. an environment name.')->defaultValue('')->end()
                        ->floatNode('timeout')->info('Seconds.')->defaultValue(5.0)->end()
                    ->end()
                ->end()
                ->arrayNode('redis')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('url')->info('Empty disables the Redis source.')->defaultValue('')->end()
                        ->scalarNode('key')->info('The full key the publisher writes; empty disables the Redis source.')->defaultValue('')->end()
                        ->booleanNode('cluster')->defaultTrue()->end()
                        ->booleanNode('persistent')->defaultTrue()->end()
                    ->end()
                ->end()
                ->arrayNode('local')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')
                            ->info('One flat JSON file per locale; "{locale}" is replaced by each supported locale.')
                            ->defaultValue('%kernel.project_dir%/src/Resources/translations/{locale}_messages_flat.json')
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => !\is_string($value) || !str_contains($value, '{locale}'))
                                ->thenInvalid('"local.path" must contain the "{locale}" placeholder, got %s.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('listeners')
                    ->info('Opt-in kernel.exception listeners that answer API requests with a JSON error envelope.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('validation')->defaultFalse()->end()
                        ->booleanNode('http_exception')->defaultFalse()->end()
                        ->booleanNode('exception')->defaultFalse()->end()
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => !\in_array($config['default_locale'], $config['supported_locales'], true))
                ->thenInvalid('"default_locale" must be one of "supported_locales".')
            ->end();
    }

    /**
     * Whether a source is switched off is never decided here: its values are
     * usually "%env()%" placeholders, which only resolve at runtime.
     *
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!\in_array($config['redis']['url'], ['', null], true) && !class_exists(\Predis\Client::class)) {
            throw new \LogicException('"remote_translation.redis.url" is set, but the Redis source needs Predis. Run "composer require predis/predis", or leave the URL empty.');
        }

        // An env value is still a placeholder string here.
        if (\is_int($config['cache']['ttl']) && $config['cache']['ttl'] < 1) {
            throw new InvalidConfigurationException(\sprintf('The value %d is too small for path "remote_translation.cache.ttl". Should be greater than or equal to 1.', $config['cache']['ttl']));
        }

        $services = $container->services();

        $services->set(LocaleResolver::class)->args([
            service('request_stack'),
            $config['locale_headers'],
            $config['supported_locales'],
            $config['default_locale'],
        ]);

        $services->set(PayloadParser::class)->args([$config['project'], $config['supported_locales']]);

        $services->set(CdnSource::class)->args([
            service('http_client')->nullOnInvalid(),
            service(PayloadParser::class),
            $config['cdn']['base_url'],
            $config['cdn']['namespace'],
            $config['project'],
            $config['cdn']['timeout'],
        ]);

        $services->set(RedisReader::class)->args([
            $config['redis']['url'],
            $config['redis']['cluster'],
            $config['redis']['persistent'],
            service('logger')->nullOnInvalid(),
        ]);

        $services->set(RedisSource::class)->args([
            service(RedisReader::class),
            service(PayloadParser::class),
            $config['redis']['key'],
        ]);

        $services->set(LocalFileSource::class)->args([$config['local']['path'], $config['supported_locales']]);

        $services->set(Catalog::class)->args([
            [service(CdnSource::class), service(RedisSource::class), service(LocalFileSource::class)],
            service(RedisSource::class),
            service(LocalFileSource::class),
            service($config['cache']['pool']),
            $config['project'],
            $config['cache']['ttl'],
            $config['cache']['version_poll_seconds'],
            service('logger')->nullOnInvalid(),
        ]);

        $services->set(MessageTranslator::class)->args([service(Catalog::class), service(LocaleResolver::class)]);

        if (class_exists(Command::class)) {
            $services->set(StatusCommand::class)
                ->args([
                    service(Catalog::class),
                    [service(CdnSource::class), service(RedisSource::class), service(LocalFileSource::class)],
                    $config['project'],
                ])
                ->tag('console.command');
        }

        // Negative priorities: error tracking and the framework's own logging
        // (priority 0 and above) have run by then, and an application's own
        // listeners, which default to 0, still take precedence.
        if ($config['listeners']['validation']) {
            if (!class_exists(ValidationFailedException::class)) {
                throw new \LogicException('"remote_translation.listeners.validation" is enabled, but the Validator component is missing. Run "composer require symfony/validator".');
            }

            $services->set(ValidationExceptionListener::class)
                ->args([service(MessageTranslator::class), $config['api_path_prefix']])
                ->tag('kernel.event_listener', ['event' => KernelEvents::EXCEPTION, 'priority' => self::VALIDATION_LISTENER_PRIORITY]);
        }

        if ($config['listeners']['http_exception']) {
            $services->set(HttpExceptionListener::class)
                ->args([service(MessageTranslator::class), $config['api_path_prefix']])
                ->tag('kernel.event_listener', ['event' => KernelEvents::EXCEPTION, 'priority' => self::HTTP_LISTENER_PRIORITY]);
        }

        if ($config['listeners']['exception']) {
            $services->set(ExceptionListener::class)
                ->args([service(MessageTranslator::class), $config['api_path_prefix'], '%kernel.debug%'])
                ->tag('kernel.event_listener', ['event' => KernelEvents::EXCEPTION, 'priority' => self::GENERIC_LISTENER_PRIORITY]);
        }
    }
}
