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

namespace League\Uri\UrlPattern;

use Closure;
use League\Uri\Exceptions\SyntaxError;
use League\Uri\UriScheme;

use function str_starts_with;

final class Component
{
    public readonly bool $hasRegexpGroup;
    public readonly bool $hasVariable;

    /**
     * @param list<Part> $parts
     */
    private function __construct(
        public readonly string $pattern,
        public readonly array $parts,
        public readonly string $regexp,
    ) {
        $hasRegexpGroup = false;
        $hasVariable = false;
        foreach ($this->parts as $part) {
            $hasRegexpGroup = $hasRegexpGroup || $part->type->hasRegexpGroup();
            $hasVariable = $hasVariable || $part->type->hasVariable();
        }

        $this->hasRegexpGroup = $hasRegexpGroup;
        $this->hasVariable = $hasVariable;
    }

    public static function fromAsterisk(): self
    {
        static $instance;
        $instance ??= self::fromPattern('*');

        return $instance;
    }

    public static function fromEmpty(): self
    {
        static $instance;
        $instance ??= self::fromPattern('');

        return $instance;
    }

    /**
     * Compiles a URLPattern component.
     *
     * When the component name is the path, the component is compiled as
     * a hierarchical path unless $opaquePath is true.
     *
     * @see https://urlpattern.spec.whatwg.org/#compile-a-component
     *
     * @throws SyntaxError
     */
    public static function fromPattern(string $pattern, ?ComponentName $name = null, bool $opaquePath = false): self
    {
        $options = ComponentName::Path === $name && $opaquePath ? ['delimiter' => '', 'prefixes' => ''] : ($name?->options() ?? ['delimiter' => '', 'prefixes' => '']);
        $parts = PathToRegexp::parse($pattern, $options['delimiter'], $options['prefixes'], self::encodingCallback($pattern, $name, $opaquePath));
        $regexp = PathToRegexp::partsToRegexp($parts, $options['delimiter']);
        PathToRegexp::isValidRegexp($regexp) || throw new SyntaxError('The pattern `'.$pattern.'` generates an invalid regular expression.');

        return new self(
            PathToRegexp::generatePatternString($parts, $options['delimiter'], $options['prefixes']),
            $parts,
            $regexp,
        );
    }

    /**
     * @return Closure(string): string
     */
    private static function encodingCallback(string $pattern, ?ComponentName $name, bool $opaquePath): Closure
    {
        return match ($name) {
            null => static fn (string $value): string => $value,
            ComponentName::Scheme => Canonicalizer::protocol(...),
            ComponentName::Username => Canonicalizer::username(...),
            ComponentName::Password => Canonicalizer::password(...),
            ComponentName::Host => self::isIpv6Hostname($pattern) ? Canonicalizer::ipv6Hostname(...) : static fn (string $value): string => Canonicalizer::hostname($value),
            ComponentName::Port => static fn (string $value): string => Canonicalizer::port($value),
            ComponentName::Path => $opaquePath ? Canonicalizer::opaquePathname(...) : Canonicalizer::pathname(...),
            ComponentName::Query => static fn (string $value): string => Canonicalizer::search($value),
            ComponentName::Fragment => Canonicalizer::hash(...),
        };
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#is-an-ipv6-address
     */
    private static function isIpv6Hostname(string $pattern): bool
    {
        return str_starts_with($pattern, '[')
            || str_starts_with($pattern, '{[')
            || str_starts_with($pattern, '\\[');
    }

    /**
     * Tells whether the component matches one of the special schemes.
     */
    public function matchesSpecialScheme(): bool
    {
        foreach (UriScheme::whatWgSpecial() as $scheme) {
            if (1 === preg_match(PathToRegexp::delimit($this->regexp), $scheme->value)) {
                return true;
            }
        }

        return false;
    }
}
