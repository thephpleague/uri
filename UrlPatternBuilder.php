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
use League\Uri\Contracts\Conditionable;
use League\Uri\Contracts\Transformable;
use League\Uri\Contracts\UriInterface;
use League\Uri\Exceptions\SyntaxError;
use League\Uri\UrlPattern\Canonicalizer;
use League\Uri\UrlPattern\Component;
use League\Uri\UrlPattern\ComponentName;
use League\Uri\UrlPattern\MatchMode;
use League\Uri\UrlPattern\Parser;
use League\Uri\UrlPattern\PathToRegexp;
use League\Uri\UrlPattern\PatternType;
use Psr\Http\Message\UriInterface as Psr7UriInterface;
use Stringable;
use Throwable;
use Uri\Rfc3986\Uri as Rfc3986Uri;
use Uri\WhatWg\Url as WhatWgUrl;

use function is_bool;
use function str_ends_with;
use function str_starts_with;
use function strrpos;
use function strtolower;
use function substr;

final class UrlPatternBuilder implements Conditionable, Transformable
{
    private ?string $scheme = null;
    private ?string $username = null;
    private ?string $password = null;
    private ?string $host = null;
    private ?string $port = null;
    private ?string $path = null;
    private ?string $query = null;
    private ?string $fragment = null;
    /** @var array<value-of<ComponentName>, string>|null */
    private ?array $baseUrl = null;

    public function __construct(
        Component|BackedEnum|Stringable|string|null $scheme = null,
        Component|BackedEnum|Stringable|string|null $username = null,
        Component|BackedEnum|Stringable|string|null $password = null,
        Component|BackedEnum|Stringable|string|null $host = null,
        Component|BackedEnum|Stringable|string|null $port = null,
        Component|BackedEnum|Stringable|string|null $path = null,
        Component|BackedEnum|Stringable|string|null $query = null,
        Component|BackedEnum|Stringable|string|null $fragment = null,
        Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string|null $baseUrl = null
    ) {
        $this
            ->scheme($scheme)
            ->username($username)
            ->password($password)
            ->host($host)
            ->port($port)
            ->path($path)
            ->query($query)
            ->fragment($fragment)
            ->baseUrl($baseUrl);
    }

    public static function from(
        Stringable|string $pattern,
        Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string|null $baseUrl = null
    ): self {
        $components = (new Parser((string) $pattern))->components();

        return new self(
            scheme: $components[ComponentName::Scheme->value] ?? null,
            username: $components[ComponentName::Username->value] ?? null,
            password: $components[ComponentName::Password->value] ?? null,
            host: $components[ComponentName::Host->value] ?? null,
            port: $components[ComponentName::Port->value] ?? null,
            path: $components[ComponentName::Path->value] ?? null,
            query: $components[ComponentName::Query->value] ?? null,
            fragment: $components[ComponentName::Fragment->value] ?? null,
            baseUrl: $baseUrl,
        );
    }

    /**
     * Tells whether the URLPattern can be built with the current Builder state.
     */
    public function validate(?PatternType $type = null): bool
    {
        try {
            $this->build(type: $type);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @throws SyntaxError if the URLPattern can not be build with the current Builder state
     */
    public function guard(?PatternType $type = null): self
    {
        try {
            $this->build(type: $type);

            return $this;
        } catch (Throwable $exception) {
            throw new SyntaxError('The current builder cannot generate a valid URL Pattern.', previous: $exception);
        }
    }

    /**
     * @throws SyntaxError
     */
    public function build(
        MatchMode $matchMode = MatchMode::CaseSensitive,
        ?PatternType $type = null
    ): UrlPattern {
        $init = $this->processInit();
        if (null !== $init[ComponentName::Scheme->value]
            && Canonicalizer::isSpecialScheme($init[ComponentName::Scheme->value])
            && null !== $init[ComponentName::Port->value]
            && (string) UriScheme::tryFrom($init[ComponentName::Scheme->value])?->port() === $init[ComponentName::Port->value]
        ) {
            $init[ComponentName::Port->value] = '';
        }

        $components = [];
        foreach ($init as $name => $pattern) {
            if (null === $pattern) {
                continue;
            }

            $componentName = ComponentName::from($name);
            $components[$name] = match ($componentName) {
                ComponentName::Path => Component::fromPattern(
                    $pattern,
                    $componentName,
                    !($components[ComponentName::Scheme->value] ?? Component::fromAsterisk())->matchesSpecialScheme()
                ),
                default => Component::fromPattern($pattern, $componentName),
            };
        }

        return match ($type) {
            null => new UrlPattern($components, $matchMode),
            PatternType::Relative => isset($components[ComponentName::Scheme->value])
                ? throw new SyntaxError('An relative URL pattern must not contain a scheme component.')
                : new UrlPattern($components, $matchMode),
            default => isset($components[ComponentName::Scheme->value])
                ? new UrlPattern($components, $matchMode)
                : throw new SyntaxError('An absolute URL pattern must contain a scheme component.'),
        };
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#process-a-urlpatterninit
     *
     * @return array<value-of<ComponentName>, ?string>
     */
    private function processInit(): array
    {
        $result = [
            ComponentName::Scheme->value => null,
            ComponentName::Username->value => $this->username,
            ComponentName::Password->value => $this->password,
            ComponentName::Host->value => null,
            ComponentName::Port->value => null,
            ComponentName::Path->value => null,
            ComponentName::Query->value => null,
            ComponentName::Fragment->value => null,
        ];

        $baseUrl = $this->baseUrl;
        if (null !== $baseUrl) {
            $escape = PathToRegexp::escapePatternString(...);
            $hasScheme = null !== $this->scheme;
            $hasHost = $hasScheme || null !== $this->host;
            $hasPort = $hasHost || null !== $this->port;
            $hasPath = $hasPort || null !== $this->path;
            $hasQuery = $hasPath || null !== $this->query;

            if (!$hasScheme) {
                $result[ComponentName::Scheme->value] = $escape($baseUrl[ComponentName::Scheme->value]);
            }

            if (!$hasHost) {
                $result[ComponentName::Host->value] = $escape($baseUrl[ComponentName::Host->value]);
            }

            if (!$hasPort) {
                $result[ComponentName::Port->value] = $baseUrl[ComponentName::Port->value];
            }

            if (!$hasPath) {
                $result[ComponentName::Path->value] = $escape($baseUrl[ComponentName::Path->value]);
            }

            if (!$hasQuery) {
                $result[ComponentName::Query->value] = $escape($baseUrl[ComponentName::Query->value]);
            }

            if (!$hasQuery && null === $this->fragment) {
                $result[ComponentName::Fragment->value] = $escape($baseUrl[ComponentName::Fragment->value]);
            }
        }

        if (null !== $this->scheme) {
            $result[ComponentName::Scheme->value] = $this->scheme;
        }

        if (null !== $this->host) {
            $result[ComponentName::Host->value] = $this->host;
        }

        if (null !== $this->port) {
            $result[ComponentName::Port->value] = $this->port;
        }

        if (null !== $this->path) {
            $path = $this->path;
            if (null !== $baseUrl && !self::hasOpaquePath($baseUrl) && !self::isAbsolutePathname($path)) {
                $basePath = PathToRegexp::escapePatternString($baseUrl[ComponentName::Path->value]);
                $slash = strrpos($basePath, '/');
                if (false !== $slash) {
                    $path = substr($basePath, 0, $slash + 1).$path;
                }
            }

            $result[ComponentName::Path->value] = $path;
        }

        if (null !== $this->query) {
            $result[ComponentName::Query->value] = $this->query;
        }

        if (null !== $this->fragment) {
            $result[ComponentName::Fragment->value] = $this->fragment;
        }

        return $result;
    }

    /**
     * @param array<value-of<ComponentName>, string> $baseUrl
     */
    private static function hasOpaquePath(array $baseUrl): bool
    {
        $path = $baseUrl[ComponentName::Path->value];

        return '' !== $path
            && '/' !== $path[0]
            && !Canonicalizer::isSpecialScheme(strtolower($baseUrl[ComponentName::Scheme->value]));
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#is-an-absolute-pathname
     */
    private static function isAbsolutePathname(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\/')
            || str_starts_with($path, '{/');
    }

    /**
     * @throws SyntaxError
     */
    private static function filter(Component|BackedEnum|Stringable|string|null $component, ComponentName $name): ?string
    {
        $component = match (true) {
            null === $component => null,
            $component instanceof Component => $component->pattern,
            $component instanceof BackedEnum => (string) $component->value,
            default => (string) $component,
        };

        if (null !== $component) {
            $component = match (true) {
                ComponentName::Scheme === $name && str_ends_with($component, ':') => substr($component, 0, -1),
                ComponentName::Query === $name && str_starts_with($component, '?'),
                ComponentName::Fragment === $name && str_starts_with($component, '#') => substr($component, 1),
                default => $component,
            };

            Component::fromPattern($component, $name);
        }

        return $component;
    }

    public function scheme(Component|BackedEnum|Stringable|string|null $scheme): self
    {
        $this->scheme = self::filter($scheme, ComponentName::Scheme);

        return $this;
    }

    public function username(Component|BackedEnum|Stringable|string|null $username): self
    {
        $this->username = self::filter($username, ComponentName::Username);

        return $this;
    }

    public function password(Component|BackedEnum|Stringable|string|null $password): self
    {
        $this->password = self::filter($password, ComponentName::Password);

        return $this;
    }

    public function host(Component|BackedEnum|Stringable|string|null $host): self
    {
        $this->host = self::filter($host, ComponentName::Host);

        return $this;
    }

    public function port(Component|BackedEnum|Stringable|string|null $port): self
    {
        $this->port = self::filter($port, ComponentName::Port);

        return $this;
    }

    public function path(Component|BackedEnum|Stringable|string|null $path): self
    {
        $this->path = self::filter($path, ComponentName::Path);

        return $this;
    }

    public function query(Component|BackedEnum|Stringable|string|null $query): self
    {
        $this->query = self::filter($query, ComponentName::Query);

        return $this;
    }

    public function fragment(Component|BackedEnum|Stringable|string|null $fragment): self
    {
        $this->fragment = self::filter($fragment, ComponentName::Fragment);

        return $this;
    }

    public function baseUrl(Rfc3986Uri|WhatWgUrl|BackedEnum|Stringable|string|null $baseUrl = null): self
    {
        if (null === $baseUrl) {
            $this->baseUrl = null;

            return $this;
        }

        // A URL string is parsed with the WHATWG URL rules, without depending on a WHATWG URL implementation.
        $components = match (true) {
            $baseUrl instanceof Rfc3986Uri,
            $baseUrl instanceof WhatWgUrl,
            $baseUrl instanceof UriInterface,
            $baseUrl instanceof Psr7UriInterface => [
                ComponentName::Scheme->value => (string) $baseUrl->getScheme(),
                ComponentName::Host->value => (string) ($baseUrl instanceof WhatWgUrl ? $baseUrl->getAsciiHost() : $baseUrl->getHost()),
                ComponentName::Port->value => (string) $baseUrl->getPort(),
                ComponentName::Path->value => $baseUrl->getPath(),
                ComponentName::Query->value => (string) $baseUrl->getQuery(),
                ComponentName::Fragment->value => (string) $baseUrl->getFragment(),
            ],
            $baseUrl instanceof BackedEnum => Canonicalizer::url((string) $baseUrl->value),
            default => Canonicalizer::url((string) $baseUrl),
        };

        '' !== $components[ComponentName::Scheme->value] || throw new SyntaxError('The BaseUrl must represent an absolute URI.');

        // The path of a special URL is never empty, but RFC 3986 and PSR-7 URI objects keep it empty.
        if ('' === $components[ComponentName::Path->value] && Canonicalizer::isSpecialScheme($components[ComponentName::Scheme->value])) {
            $components[ComponentName::Path->value] = '/';
        }

        $this->baseUrl = $components;

        return $this;
    }

    public function reset(): self
    {
        $this->scheme = null;
        $this->username = null;
        $this->password = null;
        $this->host = null;
        $this->port = null;
        $this->path = null;
        $this->query = null;
        $this->fragment = null;
        $this->baseUrl = null;

        return $this;
    }

    /**
     * Executes the given callback with the current instance
     * and returns the current instance.
     *
     * @param callable(self): self $callback
     */
    public function transform(callable $callback): static
    {
        return $callback($this);
    }

    public function when(callable|bool $condition, callable $onSuccess, ?callable $onFail = null): static
    {
        if (!is_bool($condition)) {
            $condition = $condition($this);
        }

        return match (true) {
            $condition => $onSuccess($this),
            null !== $onFail => $onFail($this),
            default => $this,
        } ?? $this;
    }
}
