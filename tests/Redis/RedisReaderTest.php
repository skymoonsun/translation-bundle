<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Redis;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Skymoonsun\TranslationBundle\Redis\RedisReader;

final class RedisReaderTest extends TestCase
{
    public function testClusterArguments(): void
    {
        self::assertSame(
            [['redis://:s3cret@redis.example.com:6379'], ['cluster' => 'redis', 'parameters' => [
                'password' => 's3cret', 'persistent' => true, 'conn_uid' => 'remote_translation',
                'timeout' => 0.5, 'read_write_timeout' => 0.5,
            ]]],
            RedisReader::buildArguments('redis://:s3cret@redis.example.com:6379', true, true),
        );
    }

    public function testStandaloneArgumentsWithoutPassword(): void
    {
        self::assertSame(
            ['redis://redis.example.com:6379', ['parameters' => [
                'persistent' => false, 'conn_uid' => 'remote_translation', 'timeout' => 0.5, 'read_write_timeout' => 0.5,
            ]]],
            RedisReader::buildArguments('redis://redis.example.com:6379', false, false),
        );
    }

    public function testUsernameAndEncodedPasswordAreForwarded(): void
    {
        $arguments = RedisReader::buildArguments('redis://app:p%40ss@redis.example.com:6379', true, false);

        self::assertNotNull($arguments);
        self::assertSame('app', $arguments[1]['parameters']['username']);
        self::assertSame('p@ss', $arguments[1]['parameters']['password']);
    }

    public function testUnusableUrlGivesNoArguments(): void
    {
        self::assertNull(RedisReader::buildArguments('not a url', true, true));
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

    public static function modes(): array
    {
        return ['cluster' => [true], 'standalone' => [false]];
    }
}
