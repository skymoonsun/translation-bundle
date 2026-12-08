<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Redis;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Skymoonsun\TranslationBundle\Redis\RedisReader;

final class RedisReaderTest extends TestCase
{
    private const SHARED = [
        'persistent' => true, 'conn_uid' => 'remote_translation', 'timeout' => 0.5, 'read_write_timeout' => 0.5,
    ];

    public function testClusterArguments(): void
    {
        $shared = ['scheme' => 'tcp', 'password' => 's3cret'] + self::SHARED;

        self::assertSame(
            [[['host' => 'redis.example.com', 'port' => 6379] + $shared], ['cluster' => 'redis', 'parameters' => $shared]],
            RedisReader::buildArguments('redis://:s3cret@redis.example.com:6379', true, true),
        );
    }

    public function testStandaloneArgumentsWithoutPassword(): void
    {
        self::assertSame(
            [['host' => 'redis.example.com', 'port' => 6379, 'scheme' => 'tcp'] + self::SHARED, []],
            RedisReader::buildArguments('redis://redis.example.com', false, true),
        );
    }

    public function testStandaloneKeepsTheDatabase(): void
    {
        $arguments = RedisReader::buildArguments('redis://redis.example.com:6380/2', false, true);

        self::assertSame(6380, $arguments[0]['port'] ?? null);
        self::assertSame(2, $arguments[0]['database'] ?? null);
        self::assertArrayNotHasKey('database', RedisReader::buildArguments('redis://redis.example.com/2', true, true)[0][0]);
    }

    /**
     * The seed connection and the nodes a cluster client discovers later must
     * authenticate with the same, decoded credentials.
     */
    public function testCredentialsAreDecodedForTheSeedAndForDiscoveredNodes(): void
    {
        $arguments = RedisReader::buildArguments('redis://app:p%40ss%2Fw@redis.example.com:6379', true, false);

        self::assertNotNull($arguments);
        foreach ([$arguments[0][0], $arguments[1]['parameters']] as $parameters) {
            self::assertSame('app', $parameters['username']);
            self::assertSame('p@ss/w', $parameters['password']);
        }
    }

    #[DataProvider('schemes')]
    public function testSchemeAppliesToTheSeedAndToDiscoveredNodes(string $url, string $expected): void
    {
        $arguments = RedisReader::buildArguments($url, true, true);

        self::assertNotNull($arguments);
        self::assertSame($expected, $arguments[0][0]['scheme']);
        self::assertSame($expected, $arguments[1]['parameters']['scheme']);
    }

    public static function schemes(): array
    {
        return [
            ['redis://redis.example.com', 'tcp'],
            ['tcp://redis.example.com', 'tcp'],
            ['rediss://redis.example.com', 'tls'],
            ['tls://redis.example.com', 'tls'],
            ['REDISS://redis.example.com', 'tls'],
        ];
    }

    public function testIpv6HostLosesItsBrackets(): void
    {
        self::assertSame('::1', RedisReader::buildArguments('redis://[::1]:6379', false, true)[0]['host'] ?? null);
    }

    #[DataProvider('unusableUrls')]
    public function testUnusableUrlGivesNoArguments(string $url): void
    {
        self::assertNull(RedisReader::buildArguments($url, true, true));
    }

    public static function unusableUrls(): array
    {
        return [['not a url'], ['redis://'], ['http://redis.example.com'], ['unix://:s3cret@redis.example.com:6379'], ['/var/run/redis.sock']];
    }

    /**
     * A URL the bundle refuses must not be echoed: it may carry a password.
     */
    public function testRefusedUrlIsNotPartOfTheError(): void
    {
        try {
            (new RedisReader('unix://:s3cret@redis.example.com:6379', true, true))->get('k');
            self::fail('Expected the URL to be refused.');
        } catch (\RuntimeException $e) {
            self::assertStringNotContainsString('s3cret', $e->getMessage());
        }
    }

    public function testBlankUrlIsNotConfigured(): void
    {
        self::assertFalse((new RedisReader('', true, true))->isConfigured());
        self::assertFalse((new RedisReader('  ', true, true))->isConfigured());
        self::assertTrue((new RedisReader('redis://redis.example.com:6379', true, true))->isConfigured());
    }

    public function testGetWithoutConfigurationThrows(): void
    {
        $this->expectException(\RuntimeException::class);

        (new RedisReader('', true, true))->get('k');
    }

    public function testGetWithUnusableUrlThrows(): void
    {
        $this->expectException(\RuntimeException::class);

        (new RedisReader('not a url', true, true))->get('k');
    }

    /**
     * Nothing listens on port 1: the real client must be built from the
     * arguments and fail on the connection, in both modes.
     */
    #[DataProvider('modes')]
    public function testUnreachableServerThrows(bool $cluster): void
    {
        $reader = new RedisReader('redis://127.0.0.1:1', $cluster, false);

        try {
            $reader->get('k');
            self::fail('Expected a connection failure.');
        } catch (\Predis\PredisException $e) {
            self::assertNotSame('', $e->getMessage());
        }
    }

    /**
     * A cluster client that failed to connect once is useless afterwards, so
     * the next read has to start from a fresh one and try the server again.
     */
    public function testClusterClientIsRebuiltAfterAFailedConnection(): void
    {
        $reader = new RedisReader('redis://127.0.0.1:1', true, false);

        $messages = [];
        foreach ([1, 2] as $attempt) {
            try {
                $reader->get('k');
                self::fail('Expected a connection failure.');
            } catch (\Predis\PredisException $e) {
                $messages[] = $e->getMessage();
            }
        }

        self::assertStringNotContainsString('No connections available', $messages[1]);
        self::assertSame($messages[0], $messages[1]);
    }

    public static function modes(): array
    {
        return ['cluster' => [true], 'standalone' => [false]];
    }
}
