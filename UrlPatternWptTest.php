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

use League\Uri\UrlPattern\MatchMode;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use Uri\WhatWg\Url;

/**
 * @phpstan-type WptInit array{
 *     protocol?: string,
 *     username?: string,
 *     password?: string,
 *     hostname?: string,
 *     port?: string,
 *     pathname?: string,
 *     search?: string,
 *     hash?: string,
 *     baseURL?: string,
 * }
 * @phpstan-type WptOptions array{ignoreCase?: bool}
 * @phpstan-type WptComponentResult array{input: string, groups: array<array-key, string|null>}
 * @phpstan-type WptMatch array{
 *     inputs?: list<WptInit|string>,
 *     protocol?: WptComponentResult,
 *     username?: WptComponentResult,
 *     password?: WptComponentResult,
 *     hostname?: WptComponentResult,
 *     port?: WptComponentResult,
 *     pathname?: WptComponentResult,
 *     search?: WptComponentResult,
 *     hash?: WptComponentResult,
 * }
 * @phpstan-type WptEntry array{
 *     pattern: list<WptInit|WptOptions|string>,
 *     inputs?: list<WptInit|string>,
 *     expected_obj?: 'error'|array<string, string>,
 *     expected_match?: 'error'|WptMatch|null,
 *     exactly_empty_components?: list<string>,
 * }
 */
final class UrlPatternWptTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../vendor/web-platform-tests/wpt/urlpattern/resources/urlpatterntestdata.json';

    private const COMPONENTS = [
        'protocol' => 'scheme',
        'username' => 'username',
        'password' => 'password',
        'hostname' => 'host',
        'port' => 'port',
        'pathname' => 'path',
        'search' => 'query',
        'hash' => 'fragment',
    ];

    private const EARLIER_COMPONENTS = [
        'protocol' => [],
        'hostname' => ['protocol'],
        'port' => ['protocol', 'hostname'],
        'username' => [],
        'password' => [],
        'pathname' => ['protocol', 'hostname', 'port'],
        'search' => ['protocol', 'hostname', 'port', 'pathname'],
        'hash' => ['protocol', 'hostname', 'port', 'pathname', 'search'],
    ];

    /**
     * @return iterable<string, array{WptEntry}>
     */
    public static function provideWptTests(): iterable
    {
        $contents = file_get_contents(self::FIXTURE);

        self::assertNotFalse($contents);

        $contents = preg_replace(
            '~\\\\uD[89AB][0-9A-Fa-f]{2}(?!\\\\uD[C-Fc-f][0-9A-Fa-f]{2})'
            .'|(?<!\\\\uD[89AB][0-9A-Fa-f]{2})\\\\uD[C-Fc-f][0-9A-Fa-f]{2}~i',
            '\\uFFFD',
            $contents,
        );

        self::assertNotNull($contents);

        /** @var list<WptEntry> $entries */
        $entries = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

        foreach ($entries as $index => $entry) {
            yield sprintf('WPT test #%d', $index) => [$entry];
        }
    }

    /**
     * @param WptEntry $entry
     */
    #[DataProvider('provideWptTests')]
    public function test_wpt_entry(array $entry): void
    {
        if ('error' === ($entry['expected_obj'] ?? null)) {
            try {
                $this->createPattern($entry['pattern']);
            } catch (Throwable) {
                $this->addToAssertionCount(1);

                return;
            }

            self::fail('Expected the URLPattern constructor to fail.');
        }

        $pattern = $this->createPattern($entry['pattern']);

        foreach (self::COMPONENTS as $wptName => $leagueName) {
            self::assertSame(
                $this->expectedPatternComponent($entry, $wptName),
                $pattern->{$leagueName},
                sprintf('Compiled pattern component "%s".', $wptName)
            );
        }

        $inputs = $entry['inputs'] ?? [];
        $input = $this->createInput($inputs[0] ?? []);
        $baseUrl = $inputs[1] ?? null;
        null === $baseUrl || is_string($baseUrl) || throw new LogicException('Unexpected input baseURL type: '.get_debug_type($baseUrl));

        if ('error' === ($entry['expected_match'] ?? null)) {
            try {
                $pattern->extract($input, $baseUrl);
            } catch (Throwable) {
                self::assertFalse($pattern->match($input, $baseUrl));

                return;
            }

            self::fail('Expected URLPattern::extract() to fail.');
        }

        $expectedMatch = $entry['expected_match'] ?? false;

        self::assertSame(
            is_array($expectedMatch),
            $pattern->match($input, $baseUrl),
            'URLPattern::match() result.'
        );

        $result = $pattern->extract($input, $baseUrl);

        if (!is_array($expectedMatch)) {
            self::assertNull($result);

            return;
        }

        self::assertNotNull($result);

        $expectedInputs = $expectedMatch['inputs'] ?? $entry['inputs'] ?? [];

        self::assertCount(
            count($expectedInputs),
            $result->inputs,
            'URLPattern result inputs count.'
        );

        foreach ($expectedInputs as $index => $expectedInput) {
            self::assertSame(
                $this->createInput($expectedInput),
                $result->inputs[$index],
                sprintf('URLPattern result input at index %d.', $index)
            );
        }

        foreach (self::COMPONENTS as $wptName => $leagueName) {
            $expectedComponent = $expectedMatch[$wptName] ?? null;

            if (null === $expectedComponent) {
                $expectedComponent = [
                    'input' => '',
                    'groups' => in_array(
                        $wptName,
                        $entry['exactly_empty_components'] ?? [],
                        true
                    ) ? [] : ['0' => ''],
                ];
            }

            $componentResult = $result->{$leagueName};

            self::assertSame(
                $expectedComponent['input'],
                $componentResult->input,
                sprintf('Result component "%s" input.', $wptName)
            );

            self::assertSame(
                $expectedComponent['groups'],
                $componentResult->variables(),
                sprintf('Result component "%s" groups.', $wptName)
            );
        }
    }

    /**
     * Port of wpt/urlpattern/resources/urlpattern-hasregexpgroups-tests.js.
     *
     * @return iterable<string, array{WptInit, bool}>
     */
    public static function provideHasRegExpGroupsTests(): iterable
    {
        yield 'match-everything pattern' => [[], false];

        foreach (array_keys(self::COMPONENTS) as $component) {
            yield 'wildcard in '.$component => [[$component => '*'], false];
            yield 'segment wildcard in '.$component => [[$component => ':foo'], false];
            yield 'optional segment wildcard in '.$component => [[$component => ':foo?'], false];
            yield 'named regexp group in '.$component => [[$component => ':foo(hi)'], true];
            yield 'anonymous regexp group in '.$component => [[$component => '(hi)'], true];

            // These components are more narrow in what they accept in any case.
            if ('protocol' !== $component && 'port' !== $component) {
                yield 'wildcards mixed in with fixed text and wildcards in '.$component => [[$component => 'a-{:hello}-z-*-a'], false];
                yield 'regexp groups mixed in with fixed text and wildcards in '.$component => [[$component => 'a-(hi)-z-(lo)-a'], true];
            }
        }

        yield 'complex pathname with no regexp' => [['pathname' => '/a/:foo/:baz?/b/*'], false];
        yield 'complex pathname with regexp' => [['pathname' => '/a/:foo/:baz([a-z]+)?/b/*'], true];
    }

    /**
     * @param WptInit $init
     */
    #[DataProvider('provideHasRegExpGroupsTests')]
    public function test_has_regexp_groups(array $init, bool $expected): void
    {
        self::assertSame($expected, $this->createPattern([$init])->hasRegexpGroup);
    }

    /**
     * @param list<WptInit|WptOptions|string> $arguments
     */
    private function createPattern(array $arguments): UrlPattern
    {
        $input = $arguments[0] ?? [];

        if (is_string($input)) {
            $baseUrl = $arguments[1] ?? null;
            $options = $arguments[2] ?? [];
            if (is_array($baseUrl)) {
                $options = $baseUrl;
                $baseUrl = null;
            }
        } else {
            // A base URL given as a separate argument is not allowed with a URLPatternInit.
            !is_string($arguments[1] ?? null) || throw new LogicException('A baseURL argument cannot be used with a URLPatternInit.');
            $baseUrl = $input['baseURL'] ?? null;
            $options = $arguments[1] ?? [];
        }

        null === $baseUrl || is_string($baseUrl) || throw new LogicException('Unexpected baseURL type: '.get_debug_type($baseUrl));

        $matchMode = ($options['ignoreCase'] ?? false)
            ? MatchMode::CaseInsensitive
            : MatchMode::CaseSensitive;

        if (is_string($input)) {
            return UrlPattern::from($input, null === $baseUrl ? null : new Url($baseUrl), $matchMode);
        }

        return (new UrlPatternBuilder(
            scheme: $input['protocol'] ?? null,
            username: $input['username'] ?? null,
            password: $input['password'] ?? null,
            host: $input['hostname'] ?? null,
            port: $input['port'] ?? null,
            path: $input['pathname'] ?? null,
            query: $input['search'] ?? null,
            fragment: $input['hash'] ?? null,
            baseUrl: null === $baseUrl ? null : new Url($baseUrl),
        ))->build(
            matchMode: $matchMode,
        );
    }

    /**
     * Converts a WPT URLPatternInit input into the array input supported by UrlPattern.
     *
     * @param WptInit|string $input
     *
     * @return string|array<string, string|null>
     */
    private function createInput(string|array $input): string|array
    {
        if (is_string($input)) {
            return $input;
        }

        $result = [];
        foreach ($input as $key => $value) {
            $result[self::COMPONENTS[$key] ?? ('baseURL' === $key ? 'baseUrl' : $key)] = $value;
        }

        return $result;
    }

    /**
     * Reproduces the WPT runner's inferred expected component pattern.
     *
     * @param WptEntry $entry
     */
    private function expectedPatternComponent(array $entry, string $component): string
    {
        $expectedObj = $entry['expected_obj'] ?? null;
        $expected = is_array($expectedObj) ? ($expectedObj[$component] ?? null) : null;

        if (null !== $expected) {
            return $expected;
        }

        if (in_array(
            $component,
            $entry['exactly_empty_components'] ?? [],
            true
        )) {
            return '';
        }

        $patternInput = $entry['pattern'][0] ?? null;

        if (is_array($patternInput)) {
            $value = $patternInput[$component] ?? null;

            if (is_string($value) && '' !== $value) {
                return $value;
            }

            foreach (self::EARLIER_COMPONENTS[$component] as $earlierComponent) {
                if (array_key_exists($earlierComponent, $patternInput)) {
                    return '*';
                }
            }
        }

        $baseUrl = $this->patternBaseUrl($entry['pattern']);

        if (null !== $baseUrl && !in_array($component, ['username', 'password'], true)) {
            return $this->baseUrlComponent($baseUrl, $component);
        }

        return '*';
    }

    /**
     * @param list<WptInit|WptOptions|string> $arguments
     */
    private function patternBaseUrl(array $arguments): ?Url
    {
        $patternInput = $arguments[0] ?? null;

        $baseUrl = is_array($patternInput)
            ? ($patternInput['baseURL'] ?? null)
            : null;

        if (null === $baseUrl && is_string($patternInput) && is_string($arguments[1] ?? null)) {
            $baseUrl = $arguments[1];
        }

        return null === $baseUrl ? null : new Url($baseUrl);
    }

    private function baseUrlComponent(Url $url, string $component): string
    {
        return match ($component) {
            'protocol' => $url->getScheme(),
            'hostname' => (string) $url->getAsciiHost(),
            'port' => (string) $url->getPort(),
            'pathname' => $url->getPath(),
            'search' => (string) $url->getQuery(),
            'hash' => (string) $url->getFragment(),
            default => '*',
        };
    }
}
