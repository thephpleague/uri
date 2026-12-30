<?php

/**
 * League.Uri (https://uri.thephpleague.com)
 *
 * (c) Ignace Nyamagana Butera <nyamsprod@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace League\Uri;

use GuzzleHttp\Psr7\Uri as Psr7Uri;
use League\Uri\Exceptions\SyntaxError;
use League\Uri\UrlPattern\Component;
use League\Uri\UrlPattern\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Stringable;
use Uri\Rfc3986\Uri as Rfc3986Uri;
use Uri\WhatWg\Url as WhatWgUrl;

use function str_replace;

final class UrlPatternTest extends TestCase
{
    #[Test]
    #[DataProvider('provideOptionalId')]
    public function it_extracts_optional_parameters(string $pattern, string $input, ?string $expected): void
    {
        $result = UrlPattern::from($pattern, 'http://example.com')->extract($input);

        self::assertInstanceOf(Result::class, $result);
        self::assertSame($expected, $result->path['id']);
        self::assertSame($expected, $result->path['id']);

    }

    public static function provideOptionalId(): iterable
    {
        yield 'missing' => ['/book/:id?', 'http://example.com/book', null];
        yield 'present' => ['/book/:id?', 'http://example.com/book/123', '123'];
        yield 'missing before another group' => ['/:id?/*', 'http://example.com/book', null];
    }

    #[Test]
    #[DataProvider('provideTilde')]
    public function it_supports_a_tilde_in_the_pattern(string $pattern, string $input, string $expected): void
    {
        self::assertSame($expected, UrlPattern::from($pattern, 'http://example.com')->extract($input)?->path['user']);
    }

    public static function provideTilde(): iterable
    {
        yield 'in the fixed part' => ['/~:user/*', 'http://example.com/~john/cv.html', 'john'];
        yield 'escaped in the fixed part' => ['/\\~:user/*', 'http://example.com/~john/cv.html', 'john'];
        yield 'in the regular expression' => ['/:user(~\w+)/*', 'http://example.com/~john/cv.html', '~john'];
        yield 'escaped in a character class of the regular expression' => ['/:user([\~\w]+)/*', 'http://example.com/~john/cv.html', '~john'];
    }

    /**
     * With the ECMAScript "v" flag, a tilde or a hyphen can only be escaped inside a character class.
     */
    #[Test]
    #[DataProvider('provideInvalidEscapeInTheRegularExpression')]
    public function it_rejects_an_escape_only_valid_inside_a_character_class(string $pattern): void
    {
        $this->expectException(SyntaxError::class);

        UrlPattern::from($pattern, 'http://example.com');
    }

    public static function provideInvalidEscapeInTheRegularExpression(): iterable
    {
        yield 'escaped tilde' => ['/:user(\~\w+)/*'];
        yield 'escaped hyphen' => ['/:user(\-\w+)/*'];
    }

    #[Test]
    public function it_detects_a_regexp_group_for_regexp_parameter(): void
    {
        $pattern = UrlPatternBuilder::from('/book/:id?(\d+)')->build();

        self::assertTrue($pattern->hasRegexpGroup);
    }

    #[Test]
    public function it_does_not_detects_a_regexp_group_for_an_optional_parameter(): void
    {
        $pattern = UrlPatternBuilder::from('/book/:id?')->build();

        self::assertFalse($pattern->hasRegexpGroup);
        self::assertSame('/book/:id?', $pattern->path);
        self::assertSame('*', $pattern->fragment);
    }

    #[Test]
    public function it_does_not_detect_a_regexp_group_for_a_fixed_pattern(): void
    {
        $pattern = UrlPatternBuilder::from('/book/123')->build();

        self::assertFalse($pattern->hasRegexpGroup);
    }

    #[Test]
    public function it_matches_a_fixed_pattern(): void
    {
        $pattern = UrlPatternBuilder::from('/book/123')->build();

        self::assertTrue($pattern->match('/book/123'));
        self::assertFalse($pattern->match('/book/456'));

        $result = $pattern->extract('/book/123');

        self::assertInstanceOf(Result::class, $result);
        self::assertFalse($result->hasValue());
        self::assertFalse($pattern->hasVariable());
    }

    #[Test]
    public function it_extracts_a_named_path_parameter(): void
    {
        $pattern = UrlPatternBuilder::from('/users/:id')->build();
        $result = $pattern->extract('/users/42');

        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->hasValue());
        self::assertTrue($pattern->hasVariable());
        self::assertSame('42', $result->path['id']);
    }

    #[Test]
    public function it_treats_a_single_host_component_as_a_host_input(): void
    {
        $pattern = (new UrlPatternBuilder())->host('{:foo}.example.com')->build();

        $result = $pattern->extract('http://xn--fi8h.example.com');

        self::assertNotNull($result);
        self::assertSame('🍅', $result->host['foo']);
    }

    #[Test]
    public function it_parses_multiple_components_as_a_uri(): void
    {
        $pattern = (new UrlPatternBuilder())
            ->scheme('https')
            ->host('{:host}.example.com')
            ->path('/users/:id')
            ->build();

        $result = $pattern->extract('https://foo.example.com/users/42');

        self::assertNotNull($result);
        self::assertSame('foo', $result->host['host']);
        self::assertSame('42', $result->path['id']);
    }

    #[Test]
    public function it_canonicalizes_a_string_input_without_a_whatwg_url_parser(): void
    {
        $pattern = UrlPattern::from('https://example.com/a%20b/:id');

        self::assertTrue($pattern->match('HTTPS://EXAMPLE.com:443/x/../a b/42'));
        self::assertTrue($pattern->match("  https:\\\\example.com\\a b\\42\t "));
        self::assertFalse($pattern->match('https://example.com:8443/a b/42'));
        self::assertFalse($pattern->match('https://exa mple.com/a b/42'));
    }

    #[Test]
    public function it_rejects_unexpected_uri_components(): void
    {
        $pattern = UrlPatternBuilder::from('/users/:id')->build();

        self::assertTrue($pattern->match('/users/42?foo=bar'));
        self::assertTrue($pattern->match('/users/42#section'));
    }

    /**
     * @param array<string, string> $expected
     */
    #[Test]
    #[DataProvider('provideGroupsWithADelimiter')]
    public function it_uses_the_delimiter_of_the_component(UrlPattern $pattern, string $input, array $expected): void
    {
        $result = $pattern->extract($input);

        self::assertInstanceOf(Result::class, $result);
        self::assertSame($expected, [
            'host' => $result->host['group'],
            'path' => $result->path['group'],
            'query' => $result->query['group'],
            'fragment' => $result->fragment['group'],
        ]);
    }

    public static function provideGroupsWithADelimiter(): iterable
    {
        yield 'host' => [
            UrlPattern::from('https://:group.example.com/'),
            'https://shop.example.com/',
            ['host' => 'shop', 'path' => null, 'query' => null, 'fragment' => null],
        ];
        yield 'path' => [
            UrlPattern::from('https://example.com/feed.:group'),
            'https://example.com/feed.tar.gz',
            ['host' => null, 'path' => 'tar.gz', 'query' => null, 'fragment' => null],
        ];
        yield 'query' => [
            UrlPattern::from('https://example.com/login?next=:group'),
            'https://example.com/login?next=/account/orders',
            ['host' => null, 'path' => null, 'query' => '/account/orders', 'fragment' => null],
        ];
        yield 'fragment' => [
            UrlPattern::from('https://example.com/#:group'),
            'https://example.com/#users/1?tab=a',
            ['host' => null, 'path' => null, 'query' => null, 'fragment' => 'users/1?tab=a'],
        ];
    }

    #[Test]
    #[DataProvider('provideGroupsInAnIpv6Host')]
    public function it_extracts_a_group_inside_an_ipv6_host(string $pattern, string $input, string $name, string $expected): void
    {
        $pattern = UrlPattern::from($pattern);

        self::assertTrue($pattern->match($input));
        self::assertSame($expected, $pattern->extract($input)?->host[$name]);
    }

    public static function provideGroupsInAnIpv6Host(): iterable
    {
        yield 'whole address' => ['http://[:address]/', 'http://[::1]/', 'address', '::1'];
        yield 'whole address with a port' => ['http://[:address]:8080/', 'http://[::1]:8080/', 'address', '::1'];
        yield 'end of the address' => ['http://[2001\\:db8\\::rest]/', 'http://[2001:db8::1]/', 'rest', ':1'];
        yield 'last hextet' => ['http://[\\:\\:ab\\::num]/', 'http://[::ab:1]/', 'num', '1'];
    }

    #[Test]
    #[DataProvider('provideInputAcrossADelimiter')]
    public function it_does_not_match_across_the_delimiter_of_the_component(UrlPattern $pattern, string $input): void
    {
        self::assertFalse($pattern->match($input));
    }

    public static function provideInputAcrossADelimiter(): iterable
    {
        yield 'host group' => [UrlPattern::from('https://:sub.example.com/'), 'https://a.shop.example.com/'];
        yield 'optional host group' => [(new UrlPatternBuilder())->host('{:sub.}?example.com')->build(), 'https://a.shop.example.com/'];
        yield 'host component instance' => [(new UrlPatternBuilder())->host(Component::fromPattern(':sub.example.com'))->build(), 'https://a.shop.example.com/'];
        yield 'path group' => [UrlPattern::from('https://example.com/:id'), 'https://example.com/1/2'];
        yield 'optional path group after a dot' => [UrlPattern::from('https://example.com/feed.:format?'), 'https://example.com/feed'];
    }

    #[Test]
    public function it_decodes_path_captures(): void
    {
        $pattern = UrlPatternBuilder::from('/:foo')->build();
        $result = $pattern->extract('/%F0%9F%8D%85');

        self::assertInstanceOf(Result::class, $result);
        self::assertSame('🍅', $result->path['foo']);
    }

    #[Test]
    public function it_extracts_multiple_groups(): void
    {
        $pattern = UrlPattern::from('http://example.com/users/:user/books/:book');
        $result = $pattern->extract('http://example.com/users/42/books/123');

        self::assertInstanceOf(Result::class, $result);
        self::assertSame('42', $result->path['user']);
        self::assertSame('123', $result->path['book']);
    }

    #[Test]
    public function it_resolves_a_relative_path_against_the_base_url(): void
    {
        $pattern = UrlPattern::from(
            '/users/:id',
            'https://example.com/api/',
        );

        self::assertTrue($pattern->match('https://example.com/users/42'));
    }

    #[Test]
    #[DataProvider('provideBaseUrlWithAnEmptyPath')]
    public function it_uses_the_root_path_of_a_special_base_url_with_an_empty_path(Rfc3986Uri|WhatWgUrl|Stringable|string $baseUrl): void
    {
        $pattern = UrlPattern::from('foo/:id', $baseUrl);

        self::assertSame('/foo/:id', $pattern->path);
        self::assertTrue($pattern->match('https://example.com/foo/bar'));
        self::assertSame('/foo/:id', (new UrlPatternBuilder(path: 'foo/:id', baseUrl: $baseUrl))->build()->path);
        self::assertSame('/', UrlPattern::from('?q=1', $baseUrl)->path);
    }

    public static function provideBaseUrlWithAnEmptyPath(): iterable
    {
        foreach (['https://example.com', 'https://example.com?a=b#c'] as $url) {
            yield 'string '.$url => [$url];
            yield 'League URI '.$url => [Uri::new($url)];
            yield 'PSR-7 URI '.$url => [Http::new($url)];
            yield 'RFC 3986 URI '.$url => [new Rfc3986Uri($url)];
            yield 'WHATWG URL '.$url => [new WhatWgUrl($url)];
        }
    }

    #[Test]
    #[DataProvider('provideBaseUrlWithAnUnchangedPath')]
    public function it_keeps_the_path_of_any_other_base_url(string $baseUrl, string $expectedPath, string $expectedBasePath): void
    {
        foreach ([$baseUrl, Uri::new($baseUrl), Http::new($baseUrl), new Rfc3986Uri($baseUrl)] as $base) {
            self::assertSame($expectedPath, UrlPattern::from('foo/bar', $base)->path);
            self::assertSame($expectedBasePath, UrlPattern::from('?q=1', $base)->path);
        }
    }

    public static function provideBaseUrlWithAnUnchangedPath(): iterable
    {
        yield 'special scheme with a path' => ['https://example.com/a/b', '/a/foo/bar', '/a/b'];
        yield 'non special scheme with an empty path' => ['foo://host', 'foo/bar', ''];
    }

    #[Test]
    #[DataProvider('provideBaseUrlWithAnEmptyPath')]
    public function it_uses_the_root_path_of_a_special_input_with_an_empty_path(Rfc3986Uri|WhatWgUrl|Stringable|string $input): void
    {
        $pattern = UrlPattern::from('https://example.com/');

        self::assertTrue($pattern->match($input));
        self::assertSame('/', $pattern->extract($input)?->path->input);
        self::assertFalse(UrlPattern::from('https://example.com/:id?')->match($input));
    }

    #[Test]
    public function it_keeps_the_empty_path_of_a_non_special_input(): void
    {
        foreach (['foo://host', Uri::new('foo://host'), Http::new('foo://host'), new Rfc3986Uri('foo://host'), new WhatWgUrl('foo://host')] as $input) {
            self::assertSame('', UrlPattern::from('foo://host')->extract($input)?->path->input);
            self::assertFalse(UrlPattern::from('foo://host/')->match($input));
        }
    }

    #[Test]
    #[DataProvider('provideInputWithTheDefaultPort')]
    public function it_ignores_the_default_port_of_a_special_input(string $scheme, Rfc3986Uri|WhatWgUrl|Stringable|string $input): void
    {
        $pattern = UrlPattern::from($scheme.'://example.com/a');

        self::assertTrue($pattern->match($input));
        self::assertSame('', $pattern->extract($input)?->port->input);
    }

    public static function provideInputWithTheDefaultPort(): iterable
    {
        foreach (['http' => 80, 'https' => 443, 'ws' => 80, 'wss' => 443, 'ftp' => 21] as $scheme => $port) {
            $url = $scheme.'://example.com:'.$port.'/a';

            yield $scheme.' string' => [$scheme, $url];
            yield $scheme.' League URI' => [$scheme, Uri::new($url)];
            yield $scheme.' PSR-7 URI' => [$scheme, new Psr7Uri($url)];
            yield $scheme.' RFC 3986 URI' => [$scheme, new Rfc3986Uri($url)];
            yield $scheme.' WHATWG URL' => [$scheme, new WhatWgUrl($url)];
        }
    }

    #[Test]
    #[DataProvider('provideInputWithAnotherPort')]
    public function it_keeps_any_other_port_of_the_input(string $url): void
    {
        foreach ([new Psr7Uri($url), new Rfc3986Uri($url), new WhatWgUrl($url)] as $input) {
            self::assertTrue(UrlPattern::from($url)->match($input));
            self::assertFalse(UrlPattern::from(str_replace(':'.$input->getPort(), '', $url))->match($input));
        }
    }

    public static function provideInputWithAnotherPort(): iterable
    {
        yield 'not a default port' => ['https://example.com:8443/a'];
        yield 'default port of another special scheme' => ['http://example.com:443/a'];
        yield 'default port of a non special scheme' => ['sftp://example.com:22/a'];
    }

    #[Test]
    #[DataProvider('provideInputWithATrailingDelimiter')]
    public function it_does_not_match_an_input_with_an_extra_trailing_delimiter(UrlPattern $pattern, string $input, string $inputWithTrailingDelimiter): void
    {
        self::assertTrue($pattern->match($input));
        self::assertFalse($pattern->match($inputWithTrailingDelimiter));
        self::assertNull($pattern->extract($inputWithTrailingDelimiter));
    }

    public static function provideInputWithATrailingDelimiter(): iterable
    {
        yield 'path' => [
            UrlPattern::from('https://example.com/foo/bar'),
            'https://example.com/foo/bar',
            'https://example.com/foo/bar/',
        ];

        yield 'path with a named group' => [
            UrlPattern::from('https://example.com/books/:id'),
            'https://example.com/books/123',
            'https://example.com/books/123/',
        ];

        yield 'path ending with a slash' => [
            UrlPattern::from('https://example.com/books/'),
            'https://example.com/books/',
            'https://example.com/books//',
        ];

        yield 'query' => [
            (new UrlPatternBuilder(query: 'q=1'))->build(),
            'https://example.com/?q=1',
            'https://example.com/?q=1?',
        ];

        yield 'fragment' => [
            (new UrlPatternBuilder(fragment: 'top'))->build(),
            'https://example.com/#top',
            'https://example.com/#top/',
        ];
    }

    #[Test]
    #[DataProvider('provideInvalidInput')]
    public function it_throws_an_exception_on_syntax_error(string $input): void
    {
        $this->expectException(SyntaxError::class);

        UrlPattern::from($input);
    }

    public static function provideInvalidInput(): iterable
    {
        yield ['https://example.org/%('];
        yield ['https://example.org/%(('];
        yield ['(\\'];
        yield ['()'];
    }

    #[Test]
    public function it_can_return_implicit_components_value(): void
    {
        $pattern = (new UrlPatternBuilder(
            path: '/hello/{:name}'
        ))
            ->host('{:subdomain.}?localhost')
            ->port('*')
            ->build();

        $result = $pattern->extract('http://api.localhost:4000/hello/john?search=world');

        self::assertInstanceOf(Result::class, $result);
        self::assertSame(4000, $result->port->integer(0, 80));

        self::assertTrue($result->query->hasValue());
        self::assertSame('search=world', $result->query->input);

        self::assertFalse($result->fragment->hasValue());
        self::assertSame('', $result->fragment->input);

        self::assertSame('/hello/john', $result->path->input);
        self::assertSame('john', $result->path->string('name'));
    }

    #[Test]
    public function it_recognizes_an_escaped_protocol_suffix(): void
    {
        $pattern = UrlPattern::from('data\\:foo*');

        self::assertSame('data', $pattern->scheme);
        self::assertSame('foo*', $pattern->path);
        self::assertSame('*', $pattern->username);
        self::assertSame('*', $pattern->password);
        self::assertSame('', $pattern->host);
        self::assertSame('', $pattern->port);
        self::assertSame('*', $pattern->query);
        self::assertSame('*', $pattern->fragment);

        self::assertTrue($pattern->match('data:foobar'));
    }

    #[Test]
    public function it_resolves_correctly_the_port(): void
    {
        $pattern = UrlPattern::from('/foo/*', 'https://example.com');

        self::assertSame('https', $pattern->scheme);
        self::assertSame('/foo/*', $pattern->path);
        self::assertSame('*', $pattern->username);
        self::assertSame('*', $pattern->password);
        self::assertSame('example.com', $pattern->host);
        self::assertSame('', $pattern->port);
        self::assertSame('*', $pattern->query);
        self::assertSame('*', $pattern->fragment);
    }

    #[Test]
    public function it_matches_any_port_when_the_builder_has_no_port(): void
    {
        $pattern = (new UrlPatternBuilder())
            ->path('/books/:id(\\d+)')
            ->host('{*.}?example.com')
            ->build();

        self::assertSame('*', $pattern->port);
        self::assertTrue($pattern->match('https://shop.example.com/books/123'));
        self::assertTrue($pattern->match('https://shop.example.com:8080/books/123'));

        $pattern = UrlPatternBuilder::from('https://example.com/books/:id')->build();

        self::assertSame('', $pattern->port);
        self::assertFalse($pattern->match('https://example.com:8080/books/123'));
    }

    #[Test]
    #[DataProvider('providePortPatternsStartingWithTheDefaultPort')]
    public function it_only_resets_a_port_pattern_equal_to_the_default_port(
        string $scheme,
        string $port,
        string $expectedPort,
        string $input,
        bool $expectedMatch,
    ): void {
        $pattern = (new UrlPatternBuilder())
            ->scheme($scheme)
            ->port($port)
            ->build();

        self::assertSame($expectedPort, $pattern->port);
        self::assertSame($expectedMatch, $pattern->match($input));
    }

    public static function providePortPatternsStartingWithTheDefaultPort(): iterable
    {
        yield 'default port is reset' => ['http', '80', '', 'http://example.com/', true];
        yield 'default port with an optional group' => ['http', '80{20}?', '80{20}?', 'http://example.com:8020/', true];
        yield 'default port with an optional group does not match the default port' => ['http', '80{20}?', '80{20}?', 'http://example.com/', false];
        yield 'default port with a trailing space' => ['http', '80 ', '80', 'http://example.com/', false];
        yield 'default port with a wildcard' => ['https', '443*', '443*', 'https://example.com:4430/', true];
        yield 'default port with a wildcard does not match the default port' => ['https', '443*', '443*', 'https://example.com/', false];
        yield 'default port of another special scheme' => ['ws', '443', '443', 'ws://example.com:443/', true];
    }
}
