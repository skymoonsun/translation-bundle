<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Tests\Locale;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Skymoonsun\TranslationBundle\Locale\LocaleResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class LocaleResolverTest extends TestCase
{
    #[DataProvider('headerValues')]
    public function testFromHeaderValue(?string $value, ?string $expected): void
    {
        self::assertSame($expected, $this->resolver()->fromHeaderValue($value));
    }

    public static function headerValues(): array
    {
        return [
            ['en-US,en;q=0.9,tr;q=0.8', 'en'],
            ['tr', 'tr'],
            ['TR', 'tr'],
            ['en;q=0.2, tr;q=0.9', 'tr'],
            ['de-DE', null],
            ['de, en;q=abc', 'en'],   // unparsable q counts as 1.0
            ['en;q=0, tr;q=0.5', 'tr'], // q=0 means "not acceptable"
            ['en;q=0', null],
            [' , ', null],
            ['', null],
            [null, null],
        ];
    }

    public function testNoRequestGivesDefault(): void
    {
        self::assertSame('tr', $this->resolver()->resolve());
    }

    public function testFirstHeaderWins(): void
    {
        $stack = $this->stackWith(['lang' => 'en', 'Accept-Language' => 'tr']);

        self::assertSame('en', $this->resolver($stack)->resolve());
    }

    public function testFallsThroughToNextHeader(): void
    {
        $stack = $this->stackWith(['lang' => 'de', 'Accept-Language' => 'en-US']);

        self::assertSame('en', $this->resolver($stack)->resolve());
    }

    public function testUnlistedHeaderIsIgnored(): void
    {
        $stack = $this->stackWith(['Accept-Language' => 'en']);

        self::assertSame('tr', $this->resolver($stack, ['lang'])->resolve());
    }

    public function testExplicitRequestBeatsTheStack(): void
    {
        $stack = $this->stackWith(['lang' => 'tr']);

        self::assertSame('en', $this->resolver($stack)->resolve($this->request(['lang' => 'en'])));
    }

    /**
     * @param list<string> $headers
     */
    private function resolver(?RequestStack $stack = null, array $headers = ['lang', 'Accept-Language']): LocaleResolver
    {
        return new LocaleResolver($stack ?? new RequestStack(), $headers, ['tr', 'en'], 'tr');
    }

    /**
     * @param array<string, string> $headers
     */
    private function stackWith(array $headers): RequestStack
    {
        $stack = new RequestStack();
        $stack->push($this->request($headers));

        return $stack;
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(array $headers): Request
    {
        $request = Request::create('/api/ok');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }
}
