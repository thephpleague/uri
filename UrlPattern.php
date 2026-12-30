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

use BackedEnum;
use League\Uri\Contracts\UriInterface;
use League\Uri\Exceptions\MissingFeature;
use League\Uri\Exceptions\SyntaxError;
use League\Uri\UrlPattern\Canonicalizer;
use League\Uri\UrlPattern\Component;
use League\Uri\UrlPattern\ComponentName;
use League\Uri\UrlPattern\ComponentResult;
use League\Uri\UrlPattern\MatchMode;
use League\Uri\UrlPattern\PatternType;
use League\Uri\UrlPattern\Result;
use Psr\Http\Message\UriInterface as Psr7UriInterface;
use Stringable;
use Throwable;
use Uri\Rfc3986\Uri as Rfc3986Uri;
use Uri\WhatWg\Url as WhatWgUrl;
use ValueError;

use function array_fill_keys;
use function array_filter;
use function array_key_exists;
use function array_map;
use function explode;
use function get_debug_type;
use function is_array;
use function str_ends_with;
use function str_starts_with;
use function strrpos;
use function substr;

/**
 * @property-read ?string $scheme
 * @property-read ?string $username
 * @property-read ?string $password
 * @property-read ?string $host
 * @property-read ?string $port
 * @property-read ?string $path
 * @property-read ?string $query
 * @property-read ?string $fragment
 */
final class UrlPattern
{
    /** @var array<value-of<ComponentName>, Component> $components */
    private readonly array $components;
    public readonly MatchMode $matchMode;
    public readonly bool $hasRegexpGroup;
    private readonly bool $hasVariable;
    public readonly PatternType $type;

    /**
     * @param array<non-empty-string, mixed> $patternComponents
     */
    public function __construct(array $patternComponents, MatchMode $matchMode = MatchMode::CaseSensitive)
    {
        $hasRegexpGroup = false;
        $hasVariable = false;
        $components = [];
        foreach (ComponentName::cases() as $name) {
            if (!array_key_exists($name->value, $patternComponents)) {
                $components[$name->value] = Component::fromAsterisk();
                continue;
            }

            $component = $patternComponents[$name->value];
            $component instanceof Component || throw new ValueError('the component must be a "'.Component::class.'"; '.get_debug_type($component).' given.');
            $components[$name->value] = $component;
            $hasRegexpGroup = $hasRegexpGroup || $component->hasRegexpGroup;
            $hasVariable = $hasVariable || $component->hasVariable;
        }

        $this->components = $components;
        $this->matchMode = $matchMode;
        $this->hasRegexpGroup = $hasRegexpGroup;
        $this->hasVariable = $hasVariable;
        $this->type = '*' !== $this->components[ComponentName::Scheme->value]->pattern ? PatternType::Absolute : PatternType::Relative;
    }

    public static function parse(
        Stringable|string $pattern,
        Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string|null $baseUrl = null,
        MatchMode $matchMode = MatchMode::CaseSensitive
    ): ?self {
        try {
            return self::from($pattern, $baseUrl, $matchMode);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @throws SyntaxError
     */
    public static function from(
        Stringable|string $pattern,
        Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string|null $baseUrl = null,
        MatchMode $matchMode = MatchMode::CaseSensitive
    ): self {

        return UrlPatternBuilder::from($pattern, $baseUrl)
            ->build(matchMode: $matchMode, type: PatternType::Absolute);
    }

    /**
     * Tells whether the input matches the pattern.
     *
     * The input can be a URL or an array of URL components using the
     * ComponentName values as keys and an optional "baseUrl" key.
     *
     * @param array<string, string|null>|Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string $input
     */
    public function match(
        Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string|array $input,
        Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string|null $baseUrl = null
    ): bool {
        try {
            return $this->extract($input, $baseUrl) instanceof Result;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Extracts the matched values from the input.
     *
     * The input can be a URL or an array of URL components using the
     * ComponentName values as keys and an optional "baseUrl" key.
     *
     * @param array<string, string|null>|Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string $input
     *
     * @throws SyntaxError
     */
    public function extract(
        Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string|array $input,
        Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string|null $baseUrl = null
    ): ?Result {
        $components = self::components($input, $baseUrl);
        if (null === $components) {
            return null;
        }

        $result = [];
        foreach ($this->components as $name => $component) {
            $found = ComponentResult::extract($components[$name], $component, ComponentName::from($name), $this->matchMode);
            if (null === $found) {
                return null;
            }

            $result[$name] = $found;
        }

        $inputs = [self::inputToString($input)];
        if (null !== $baseUrl) {
            $inputs[] = self::inputToString($baseUrl);
        }

        return Result::tryFrom($result, $inputs);
    }

    /**
     * @param array<string, string|null>|Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string $input
     *
     * @return array<string, string|null>|string
     */
    private static function inputToString(Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string|array $input): array|string
    {
        return is_array($input) ? $input : self::toUrlString($input);
    }

    private static function toUrlString(Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string $input): string
    {
        return match (true) {
            $input instanceof Rfc3986Uri => $input->toString(),
            $input instanceof WhatWgUrl => $input->toAsciiString(),
            $input instanceof BackedEnum => (string) $input->value,
            default => (string) $input,
        };
    }

    public function hasVariable(): bool
    {
        return $this->hasVariable;
    }

    public function __get(string $name): string
    {
        $key = ComponentName::tryFrom($name)?->value;
        null !== $key || throw new ValueError('the property named "'.$name.'" does not exist.');

        return $this->components[$key]->pattern;
    }

    /**
     * @return array<value-of<ComponentName>, string>
     */
    public function __debugInfo(): array
    {
        return array_map(static fn (Component $component): string => $component->pattern, $this->components);
    }

    /**
     * @param array<string, string|null>|Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string $input
     *
     * @throws SyntaxError
     *
     * @return array<value-of<ComponentName>, string>|null
     */
    private static function components(
        WhatWgUrl|Rfc3986Uri|Stringable|BackedEnum|string|array $input,
        Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string|null $baseUrl
    ): ?array {
        if (is_array($input)) {
            null === $baseUrl || throw new SyntaxError('A base URL can not be used with an array input; use the "baseUrl" key instead.');

            try {
                return self::processInit($input);
            } catch (MissingFeature $exception) {
                throw $exception;
            } catch (Throwable) {
                return null;
            }
        }

        if (null !== $baseUrl) {
            try {
                return Canonicalizer::resolve(self::toUrlString($input), self::toUrlString($baseUrl));
            } catch (SyntaxError) {
                return null;
            }
        }

        if ($input instanceof Rfc3986Uri || $input instanceof WhatWgUrl || $input instanceof UriInterface || $input instanceof Psr7UriInterface) {
            return self::urlComponents($input);
        }

        try {
            return Canonicalizer::url(self::toUrlString($input));
        } catch (SyntaxError) {
            return null;
        }
    }

    /**
     * @return array<value-of<ComponentName>, string>
     */
    private static function urlComponents(WhatWgUrl|Rfc3986Uri|UriInterface|Psr7UriInterface $input): array
    {
        $scheme = (string) $input->getScheme();
        $port = (string) $input->getPort();
        $path = $input->getPath();
        // A special URL has no default port and no empty path, but RFC 3986 and PSR-7 URI objects can keep them.
        if (Canonicalizer::isSpecialScheme($scheme)) {
            $port = (string) UriScheme::tryFrom($scheme)?->port() === $port ? '' : $port;
            $path = '' === $path ? '/' : $path;
        }

        if ($input instanceof Psr7UriInterface) {
            $username = '';
            $password = '';
            $userInfo = $input->getUserInfo();
            if ('' !== $userInfo) {
                [$username, $password] = explode(':', $userInfo, 2) + [1 => ''];
            }

            return [
                ComponentName::Scheme->value => $scheme,
                ComponentName::Username->value => $username,
                ComponentName::Password->value => $password,
                ComponentName::Host->value => $input->getHost(),
                ComponentName::Port->value => $port,
                ComponentName::Path->value => $path,
                ComponentName::Query->value => $input->getQuery(),
                ComponentName::Fragment->value => $input->getFragment(),
            ];
        }

        return [
            ComponentName::Scheme->value => $scheme,
            ComponentName::Username->value => (string) $input->getUsername(),
            ComponentName::Password->value => (string) $input->getPassword(),
            ComponentName::Host->value => (string) ($input instanceof WhatWgUrl ? $input->getAsciiHost() : $input->getHost()),
            ComponentName::Port->value => $port,
            ComponentName::Path->value => $path,
            ComponentName::Query->value => (string) $input->getQuery(),
            ComponentName::Fragment->value => (string) $input->getFragment(),
        ];
    }

    /**
     * Processes the array input as a URLPatternInit dictionary of type "url".
     *
     * @see https://urlpattern.spec.whatwg.org/#process-a-urlpatterninit
     *
     * @param array<string, string|null> $init
     *
     * @throws MissingFeature
     * @throws SyntaxError
     *
     * @return array<value-of<ComponentName>, string>
     */
    private static function processInit(array $init): array
    {
        $value = static fn (ComponentName $name): ?string => $init[$name->value] ?? null;

        $scheme = $value(ComponentName::Scheme);
        $username = $value(ComponentName::Username);
        $password = $value(ComponentName::Password);
        $host = $value(ComponentName::Host);
        $port = $value(ComponentName::Port);
        $path = $value(ComponentName::Path);
        $query = $value(ComponentName::Query);
        $fragment = $value(ComponentName::Fragment);

        $result = array_fill_keys(array_map(static fn (ComponentName $name): string => $name->value, ComponentName::cases()), '');

        $baseComponents = null;
        if (null !== ($init['baseUrl'] ?? null)) {
            $baseComponents = Canonicalizer::url((string) $init['baseUrl']);
            '' !== $baseComponents[ComponentName::Scheme->value] || throw new SyntaxError('The base URL `'.$init['baseUrl'].'` must be an absolute URL.');
            $has = static fn (?string ...$values): bool => [] !== array_filter($values, static fn (?string $v): bool => null !== $v);

            if (null === $scheme) {
                $result[ComponentName::Scheme->value] = $baseComponents[ComponentName::Scheme->value];
            }

            if (!$has($scheme, $host, $port, $username)) {
                $result[ComponentName::Username->value] = $baseComponents[ComponentName::Username->value];
            }

            if (!$has($scheme, $host, $port, $username, $password)) {
                $result[ComponentName::Password->value] = $baseComponents[ComponentName::Password->value];
            }

            if (!$has($scheme, $host)) {
                $result[ComponentName::Host->value] = $baseComponents[ComponentName::Host->value];
            }

            if (!$has($scheme, $host, $port)) {
                $result[ComponentName::Port->value] = $baseComponents[ComponentName::Port->value];
            }

            if (!$has($scheme, $host, $port, $path)) {
                $result[ComponentName::Path->value] = $baseComponents[ComponentName::Path->value];
            }

            if (!$has($scheme, $host, $port, $path, $query)) {
                $result[ComponentName::Query->value] = $baseComponents[ComponentName::Query->value];
            }

            if (!$has($scheme, $host, $port, $path, $query, $fragment)) {
                $result[ComponentName::Fragment->value] = $baseComponents[ComponentName::Fragment->value];
            }
        }

        if (null !== $scheme) {
            $result[ComponentName::Scheme->value] = Canonicalizer::protocol(str_ends_with($scheme, ':') ? substr($scheme, 0, -1) : $scheme);
        }

        $protocol = $result[ComponentName::Scheme->value];

        if (null !== $username) {
            $result[ComponentName::Username->value] = Canonicalizer::username($username);
        }

        if (null !== $password) {
            $result[ComponentName::Password->value] = Canonicalizer::password($password);
        }

        if (null !== $host) {
            $result[ComponentName::Host->value] = Canonicalizer::hostname($host, $protocol);
        }

        if (null !== $port) {
            $result[ComponentName::Port->value] = Canonicalizer::port($port, $protocol);
        }

        if (null !== $path) {
            if (null !== $baseComponents && !str_starts_with($path, '/') && (Canonicalizer::isSpecialScheme($baseComponents[ComponentName::Scheme->value]) || str_starts_with($baseComponents[ComponentName::Path->value], '/'))) {
                $basePath = $baseComponents[ComponentName::Path->value];
                $slash = strrpos($basePath, '/');
                if (false !== $slash) {
                    $path = substr($basePath, 0, $slash + 1).$path;
                }
            }

            $result[ComponentName::Path->value] = '' === $protocol || Canonicalizer::isSpecialScheme($protocol)
                ? Canonicalizer::pathname($path)
                : Canonicalizer::opaquePathname($path);
        }

        if (null !== $query) {
            $result[ComponentName::Query->value] = Canonicalizer::search(str_starts_with($query, '?') ? substr($query, 1) : $query, $protocol);
        }

        if (null !== $fragment) {
            $result[ComponentName::Fragment->value] = Canonicalizer::hash(str_starts_with($fragment, '#') ? substr($fragment, 1) : $fragment);
        }

        return $result;
    }
}
