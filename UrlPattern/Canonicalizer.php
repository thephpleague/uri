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

use League\Uri\Exceptions\SyntaxError;
use League\Uri\Idna\Converter as IdnaConverter;
use League\Uri\UriScheme;
use League\Uri\UriString;

use function array_map;
use function array_pop;
use function array_slice;
use function bin2hex;
use function count;
use function ctype_digit;
use function ctype_xdigit;
use function dechex;
use function explode;
use function hexdec;
use function implode;
use function in_array;
use function ltrim;
use function octdec;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_replace_callback;
use function rawurldecode;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpbrk;
use function strrpos;
use function strtolower;
use function strtoupper;
use function substr;
use function trim;

/**
 * The URLPattern encoding callbacks.
 *
 * Each callback implements the WHATWG URL parser state the URLPattern
 * specification runs against a dummy URL, without relying on a WHATWG URL
 * implementation being available.
 *
 * @see https://urlpattern.spec.whatwg.org/#canon-encoding-callbacks
 *
 * @internal
 */
final class Canonicalizer
{
    /** @see https://url.spec.whatwg.org/#fragment-percent-encode-set */
    private const FRAGMENT_SET = ' "<>`';
    /** @see https://url.spec.whatwg.org/#query-percent-encode-set */
    private const QUERY_SET = ' "#<>';
    /** @see https://url.spec.whatwg.org/#special-query-percent-encode-set */
    private const SPECIAL_QUERY_SET = self::QUERY_SET."'";
    /** @see https://url.spec.whatwg.org/#path-percent-encode-set */
    private const PATH_SET = self::QUERY_SET.'?^`{}';
    /** @see https://url.spec.whatwg.org/#userinfo-percent-encode-set */
    private const USERINFO_SET = self::PATH_SET.'/:;=@[\\]|';

    /** @see https://url.spec.whatwg.org/#forbidden-host-code-point */
    private const FORBIDDEN_HOST_CODE_POINTS = "\x00\t\n\r #/:<>?@[\\]^|";
    /** @see https://url.spec.whatwg.org/#forbidden-domain-code-point */
    private const REGEXP_FORBIDDEN_DOMAIN_CODE_POINTS = '/[\x00-\x20#\/:<>?@\[\\\\\]^|%\x7F]/';

    private const REGEXP_URL_SCHEME = '/^(?<scheme>[A-Za-z][-+.A-Za-z0-9]*):/';
    private const REGEXP_C0_CONTROL_OR_SPACE = '/[\x00-\x20\x7F]/';
    /** @see https://url.spec.whatwg.org/#normalized-windows-drive-letter */
    private const REGEXP_FILE_DRIVE_LETTER = '/^\/[A-Za-z]:(?=\/|$)/';

    /**
     * @see https://url.spec.whatwg.org/#special-scheme
     */
    public static function isSpecialScheme(string $scheme): bool
    {
        return UriScheme::File->value === $scheme || (UriScheme::tryFrom($scheme)?->isWhatWgSpecial() ?? false);
    }

    /**
     * Parses a URL string into its canonical URLPattern components.
     *
     * Absolute URLs follow the WHATWG URL parser without depending on a WHATWG
     * URL implementation, so matching gives the same result on every PHP version.
     * Relative references are canonicalized as-is, without a scheme; use
     * Canonicalizer::resolve() to resolve them against a base URL.
     *
     * @see https://url.spec.whatwg.org/#concept-basic-url-parser
     *
     * @throws SyntaxError
     *
     * @return array<value-of<ComponentName>, string>
     */
    public static function url(string $input): array
    {
        $url = self::removeTabAndNewline(trim($input, "\x00..\x20"));
        $scheme = '';
        $rest = $url;
        if (1 === preg_match(self::REGEXP_URL_SCHEME, $url, $matches)) {
            $scheme = strtolower($matches['scheme']);
            $rest = substr($url, strlen($matches['scheme']) + 1);
        }

        $isSpecial = self::isSpecialScheme($scheme);
        if ($isSpecial) {
            // "\" is a path separator before the query and the fragment.
            $offset = strcspn($rest, '?#');
            $rest = str_replace('\\', '/', substr($rest, 0, $offset)).substr($rest, $offset);
            // Special URLs always have an authority, whatever the number of slashes.
            $rest = match (true) {
                'file' !== $scheme => '//'.ltrim($rest, '/'),
                str_starts_with($rest, '//') => $rest,
                str_starts_with($rest, '/') => '//'.$rest,
                default => '///'.$rest,
            };
        }

        $authority = null;
        $path = $rest;
        if (str_starts_with($rest, '//')) {
            $offset = 2 + strcspn($rest, '/?#', 2);
            $authority = substr($rest, 2, $offset - 2);
            $path = substr($rest, $offset);
            // Only the last "@" ends the userinfo.
            $at = strrpos($authority, '@');
            if (false !== $at) {
                $authority = str_replace('@', '%40', substr($authority, 0, $at)).substr($authority, $at);
            }

            // A file URL host can not carry a userinfo or a port.
            'file' !== $scheme
                || 1 !== preg_match('/[@:]/', (string) preg_replace('/\[[^\]]*\]/', '', $authority))
                || throw new SyntaxError('The URL `'.$input.'` file host can not contain a userinfo or a port.');

            $host = substr($authority, false === $at ? 0 : $at + 1);
            $host = (string) preg_replace(',:[^:\]]*$,', '', $host);
            1 !== preg_match(self::REGEXP_C0_CONTROL_OR_SPACE, $host) || throw new SyntaxError('The URL `'.$input.'` host contains a forbidden host code point.');
        }

        $rawPath = substr($path, 0, strcspn($path, '?#'));
        $encode = static fn (string $value): string => (string) preg_replace_callback(
            self::REGEXP_C0_CONTROL_OR_SPACE,
            static fn (array $matches): string => '%'.strtoupper(bin2hex($matches[0])),
            $value
        );

        $components = UriString::parse($encode(('' === $scheme ? '' : $scheme.':').(null === $authority ? '' : '//'.$authority).$path));
        $host = $components['host'];
        if ($isSpecial) {
            ('file' === $scheme || '' !== (string) $host) || throw new SyntaxError('The URL `'.$input.'` host can not be empty.');
            if ('file' === $scheme && 'localhost' === strtolower((string) $host)) {
                $host = '';
            }
        }

        $path = $components['path'];
        if ($isSpecial && '' === $path) {
            $path = '/';
        }

        return [
            ComponentName::Scheme->value => $scheme,
            ComponentName::Username->value => self::username((string) $components['user']),
            ComponentName::Password->value => self::password((string) $components['pass']),
            ComponentName::Host->value => null === $host ? '' : self::hostname($host, '' === $scheme ? null : $scheme),
            ComponentName::Port->value => self::port((string) $components['port'], '' === $scheme ? null : $scheme),
            ComponentName::Path->value => '' !== $scheme && null === $authority && !str_starts_with($rawPath, '/') ? self::opaquePathname($rawPath) : self::pathname($path),
            ComponentName::Query->value => self::search((string) $components['query'], $scheme),
            ComponentName::Fragment->value => self::hash((string) $components['fragment']),
        ];
    }

    /**
     * Resolves a URL string against a base URL into its canonical URLPattern components.
     *
     * Follows the WHATWG URL parser rules for relative URLs without depending on a
     * WHATWG URL implementation: backslashes and extra leading slashes in special
     * URLs, special URLs repeating the base scheme (ie: "http:foo"), and base URLs
     * with an opaque path, which only accept a fragment-only reference.
     *
     * @see https://url.spec.whatwg.org/#concept-basic-url-parser
     *
     * @throws SyntaxError
     *
     * @return array<value-of<ComponentName>, string>
     */
    public static function resolve(string $input, string $baseUrl): array
    {
        $base = self::url($baseUrl);
        $scheme = $base[ComponentName::Scheme->value];
        '' !== $scheme || throw new SyntaxError('The base URL `'.$baseUrl.'` must be an absolute URL.');

        $isSpecial = self::isSpecialScheme($scheme);
        $reference = self::removeTabAndNewline(trim($input, "\x00..\x20"));
        if (1 === preg_match(self::REGEXP_URL_SCHEME, $reference, $matches)) {
            // Only a special URL repeating its base scheme is still relative.
            if (!$isSpecial || strtolower($matches['scheme']) !== $scheme) {
                return self::url($reference);
            }

            $reference = substr($reference, strlen($matches[0]));
        }

        if (!$isSpecial && '' === $base[ComponentName::Host->value] && !str_starts_with($base[ComponentName::Path->value], '/')) {
            str_starts_with($reference, '#') || throw new SyntaxError('The URL `'.$input.'` can not be resolved against a base URL with an opaque path.');

            return [...$base, ComponentName::Fragment->value => self::hash(substr($reference, 1))];
        }

        if ($isSpecial) {
            // "\" is a path separator before the query and the fragment.
            $offset = strcspn($reference, '?#');
            $reference = str_replace('\\', '/', substr($reference, 0, $offset)).substr($reference, $offset);
            // Special URLs ignore any extra slashes before the authority.
            if (str_starts_with($reference, '//')) {
                return self::url($scheme.':'.$reference);
            }
        }

        $encoded = (string) preg_replace_callback(
            self::REGEXP_C0_CONTROL_OR_SPACE,
            static fn (array $matches): string => '%'.strtoupper(bin2hex($matches[0])),
            $reference
        );

        $components = self::url(UriString::resolve($encoded, self::serialize($base)));
        // A file URL never leaves the Windows drive letter of its base path.
        if ('file' === $scheme
            && 1 === preg_match(self::REGEXP_FILE_DRIVE_LETTER, $base[ComponentName::Path->value], $drive)
            && 1 !== preg_match(self::REGEXP_FILE_DRIVE_LETTER, $components[ComponentName::Path->value])
        ) {
            $components[ComponentName::Path->value] = $drive[0].$components[ComponentName::Path->value];
        }

        return $components;
    }

    /**
     * @param array<value-of<ComponentName>, string> $components
     */
    private static function serialize(array $components): string
    {
        $scheme = $components[ComponentName::Scheme->value];
        $host = $components[ComponentName::Host->value];
        $authority = '';
        if ('' !== $host || self::isSpecialScheme($scheme)) {
            $userInfo = $components[ComponentName::Username->value];
            if ('' !== $components[ComponentName::Password->value]) {
                $userInfo .= ':'.$components[ComponentName::Password->value];
            }

            $port = $components[ComponentName::Port->value];
            $authority = '//'.('' === $userInfo ? '' : $userInfo.'@').$host.('' === $port ? '' : ':'.$port);
        }

        $query = $components[ComponentName::Query->value];
        $fragment = $components[ComponentName::Fragment->value];

        return $scheme.':'.$authority.$components[ComponentName::Path->value]
            .('' === $query ? '' : '?'.$query)
            .('' === $fragment ? '' : '#'.$fragment);
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#canonicalize-a-protocol
     *
     * @throws SyntaxError
     */
    public static function protocol(string $value): string
    {
        return match (true) {
            '' === $value => '',
            1 === preg_match('/^[A-Za-z][-+.A-Za-z0-9]*$/', $value) => strtolower($value),
            default => throw new SyntaxError('Invalid protocol "'.$value.'".'),
        };
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#canonicalize-a-username
     * @see https://url.spec.whatwg.org/#set-the-username
     */
    public static function username(string $value): string
    {
        return self::percentEncode($value, self::USERINFO_SET);
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#canonicalize-a-password
     * @see https://url.spec.whatwg.org/#set-the-password
     */
    public static function password(string $value): string
    {
        return self::percentEncode($value, self::USERINFO_SET);
    }

    /**
     * Runs the URL parser hostname state with a state override.
     *
     * Without a protocol the hostname is parsed as a special URL hostname.
     *
     * @see https://urlpattern.spec.whatwg.org/#canonicalize-a-hostname
     * @see https://url.spec.whatwg.org/#hostname-state
     *
     * @throws SyntaxError
     */
    public static function hostname(string $value, ?string $protocol = null): string
    {
        if ('' === $value) {
            return '';
        }

        $isSpecial = null === $protocol || '' === $protocol || self::isSpecialScheme($protocol);
        $value = self::removeTabAndNewline($value);
        $buffer = '';
        $insideBrackets = false;
        $length = strlen($value);
        for ($index = 0; $index < $length; ++$index) {
            $char = $value[$index];
            if (':' === $char && !$insideBrackets) {
                throw new SyntaxError('Invalid hostname "'.$value.'": a port can not be set with the hostname.');
            }

            if ('/' === $char || '?' === $char || '#' === $char || ($isSpecial && '\\' === $char)) {
                break;
            }

            $insideBrackets = match ($char) {
                '[' => true,
                ']' => false,
                default => $insideBrackets,
            };

            $buffer .= $char;
        }

        if ('' === $buffer) {
            !$isSpecial || throw new SyntaxError('Invalid hostname "'.$value.'": the hostname can not be empty.');

            return '';
        }

        return self::host($buffer, !$isSpecial);
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#canonicalize-an-ipv6-hostname
     *
     * @throws SyntaxError
     */
    public static function ipv6Hostname(string $value): string
    {
        1 === preg_match('/^[0-9A-Fa-f\[\]:]*$/', $value) || throw new SyntaxError('Invalid IPv6 hostname "'.$value.'".');

        return strtolower($value);
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#canonicalize-a-port
     *
     * @throws SyntaxError
     */
    public static function port(string $value, ?string $protocol = null): string
    {
        if ('' === $value) {
            return '';
        }

        $value = self::removeTabAndNewline($value);
        1 === preg_match('/^(?<port>\d+)/', $value, $matches) || throw new SyntaxError('Invalid port "'.$value.'".');
        $port = ltrim($matches['port'], '0');
        $port = '' === $port ? '0' : $port;
        (strlen($port) <= 5 && (int) $port <= 65535) || throw new SyntaxError('Invalid port "'.$value.'".');

        if (null !== $protocol && UriScheme::tryFrom($protocol)?->port() === (int) $port) {
            return '';
        }

        return $port;
    }

    /**
     * Runs the URL parser path start state with a state override on a non-special URL.
     *
     * @see https://urlpattern.spec.whatwg.org/#canonicalize-a-pathname
     * @see https://url.spec.whatwg.org/#path-state
     */
    public static function pathname(string $value): string
    {
        if ('' === $value) {
            return '';
        }

        $leadingSlash = str_starts_with($value, '/');
        $segments = explode('/', self::removeTabAndNewline($leadingSlash ? $value : '/-'.$value));
        $lastIndex = count($segments) - 1;
        $path = [];
        foreach (array_slice($segments, 1, null, true) as $index => $segment) {
            $isLast = $lastIndex === $index;
            if (self::isDoubleDotSegment($segment)) {
                array_pop($path);
                if ($isLast) {
                    $path[] = '';
                }

                continue;
            }

            if (self::isSingleDotSegment($segment)) {
                if ($isLast) {
                    $path[] = '';
                }

                continue;
            }

            $path[] = self::percentEncode($segment, self::PATH_SET);
        }

        $result = '/'.implode('/', $path);

        return $leadingSlash ? $result : substr($result, 2);
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#canonicalize-an-opaque-pathname
     */
    public static function opaquePathname(string $value): string
    {
        return self::percentEncode(self::removeTabAndNewline($value), '');
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#canonicalize-a-search
     * @see https://url.spec.whatwg.org/#query-state
     */
    public static function search(string $value, ?string $protocol = null): string
    {
        return self::percentEncode(
            self::removeTabAndNewline($value),
            null !== $protocol && self::isSpecialScheme($protocol) ? self::SPECIAL_QUERY_SET : self::QUERY_SET
        );
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#canonicalize-a-hash
     * @see https://url.spec.whatwg.org/#fragment-state
     */
    public static function hash(string $value): string
    {
        return self::percentEncode(self::removeTabAndNewline($value), self::FRAGMENT_SET);
    }

    /**
     * @see https://url.spec.whatwg.org/#concept-host-parser
     *
     * @throws SyntaxError
     */
    private static function host(string $input, bool $isOpaque): string
    {
        if (str_starts_with($input, '[')) {
            str_ends_with($input, ']') || throw new SyntaxError('Invalid IPv6 hostname "'.$input.'".');

            return '['.self::serializeIpv6(self::parseIpv6(substr($input, 1, -1))).']';
        }

        if ($isOpaque) {
            false === strpbrk($input, self::FORBIDDEN_HOST_CODE_POINTS) || throw new SyntaxError('Invalid hostname "'.$input.'": it contains a forbidden host code point.');

            return self::percentEncode($input, '');
        }

        $asciiDomain = self::domainToAscii(rawurldecode($input));
        if (!self::endsInANumber($asciiDomain)) {
            return $asciiDomain;
        }

        $ipv4 = self::parseIpv4($asciiDomain);

        return implode('.', [$ipv4 >> 24, ($ipv4 >> 16) & 0xFF, ($ipv4 >> 8) & 0xFF, $ipv4 & 0xFF]);
    }

    /**
     * @see https://url.spec.whatwg.org/#concept-domain-to-ascii
     *
     * @throws SyntaxError
     */
    private static function domainToAscii(string $domain): string
    {
        1 === preg_match('//u', $domain) || throw new SyntaxError('Invalid hostname "'.$domain.'": it is not valid UTF-8.');

        $idnaResult = IdnaConverter::domainToAscii($domain);
        !$idnaResult->hasErrors() || throw new SyntaxError('Invalid hostname "'.$domain.'": it can not be converted to ASCII.');
        $result = $idnaResult->domain();

        1 !== preg_match(self::REGEXP_FORBIDDEN_DOMAIN_CODE_POINTS, $result) || throw new SyntaxError('Invalid hostname "'.$domain.'": it contains a forbidden domain code point.');

        return $result;
    }

    /**
     * @see https://url.spec.whatwg.org/#ends-in-a-number-checker
     */
    private static function endsInANumber(string $domain): bool
    {
        $parts = explode('.', $domain);
        if ('' === $parts[count($parts) - 1]) {
            if (1 === count($parts)) {
                return false;
            }

            array_pop($parts);
        }

        $last = $parts[count($parts) - 1];

        return ('' !== $last && ctype_digit($last)) || null !== self::parseIpv4Number($last);
    }

    /**
     * @see https://url.spec.whatwg.org/#concept-ipv4-parser
     *
     * @throws SyntaxError
     */
    private static function parseIpv4(string $input): int
    {
        $parts = explode('.', $input);
        if ('' === $parts[count($parts) - 1] && 1 < count($parts)) {
            array_pop($parts);
        }

        4 >= count($parts) || throw new SyntaxError('Invalid IPv4 hostname "'.$input.'".');

        $numbers = [];
        foreach ($parts as $part) {
            $numbers[] = self::parseIpv4Number($part) ?? throw new SyntaxError('Invalid IPv4 hostname "'.$input.'".');
        }

        $last = array_pop($numbers);
        $ipv4 = 0;
        foreach ($numbers as $index => $number) {
            255 >= $number || throw new SyntaxError('Invalid IPv4 hostname "'.$input.'".');
            $ipv4 += $number << (8 * (3 - $index));
        }

        $last < 256 ** (4 - count($numbers)) || throw new SyntaxError('Invalid IPv4 hostname "'.$input.'".');

        return $ipv4 + $last;
    }

    /**
     * Returns null on failure; numbers above 2^32 are capped since they always fail the IPv4 parser.
     *
     * @see https://url.spec.whatwg.org/#ipv4-number-parser
     */
    private static function parseIpv4Number(string $input): ?int
    {
        if ('' === $input) {
            return null;
        }

        [$digits, $radix] = match (true) {
            str_starts_with($input, '0x'), str_starts_with($input, '0X') => [substr($input, 2), 16],
            1 < strlen($input) && str_starts_with($input, '0') => [substr($input, 1), 8],
            default => [$input, 10],
        };

        if ('' === $digits) {
            return 0;
        }

        $isValid = match ($radix) {
            16 => ctype_xdigit($digits),
            8 => 1 === preg_match('/^[0-7]+$/', $digits),
            default => ctype_digit($digits),
        };

        if (!$isValid) {
            return null;
        }

        $digits = ltrim($digits, '0');
        if (strlen($digits) > ['16' => 9, '8' => 12, '10' => 11][(string) $radix]) {
            return 1 << 33;
        }

        return match ($radix) {
            16 => (int) hexdec('0'.$digits),
            8 => (int) octdec('0'.$digits),
            default => (int) ('0'.$digits),
        };
    }

    /**
     * @see https://url.spec.whatwg.org/#concept-ipv6-parser
     *
     * @throws SyntaxError
     *
     * @return array<int, int>
     */
    private static function parseIpv6(string $input): array
    {
        $fail = static fn (): SyntaxError => new SyntaxError('Invalid IPv6 hostname "['.$input.']".');
        $address = [0, 0, 0, 0, 0, 0, 0, 0];
        $pieceIndex = 0;
        $compress = null;
        $pointer = 0;
        $length = strlen($input);
        $char = static fn (int $at): ?string => $at < $length ? $input[$at] : null;

        if (':' === $char($pointer)) {
            ':' === $char($pointer + 1) || throw $fail();
            $pointer += 2;
            $compress = ++$pieceIndex;
        }

        while (null !== $char($pointer)) {
            8 !== $pieceIndex || throw $fail();
            if (':' === $char($pointer)) {
                null === $compress || throw $fail();
                ++$pointer;
                $compress = ++$pieceIndex;

                continue;
            }

            $value = 0;
            $hexLength = 0;
            while ($hexLength < 4 && null !== ($c = $char($pointer)) && ctype_xdigit($c)) {
                $value = $value * 0x10 + (int) hexdec($c);
                ++$pointer;
                ++$hexLength;
            }

            if ('.' === $char($pointer)) {
                0 !== $hexLength || throw $fail();
                $pointer -= $hexLength;
                6 >= $pieceIndex || throw $fail();
                $numbersSeen = 0;
                while (null !== $char($pointer)) {
                    if (0 < $numbersSeen) {
                        ('.' === $char($pointer) && $numbersSeen < 4) || throw $fail();
                        ++$pointer;
                    }

                    null !== ($c = $char($pointer)) && ctype_digit($c) || throw $fail();
                    $ipv4Piece = (int) $c;
                    ++$pointer;
                    while (null !== ($c = $char($pointer)) && ctype_digit($c)) {
                        0 !== $ipv4Piece || throw $fail();
                        $ipv4Piece = $ipv4Piece * 10 + (int) $c;
                        255 >= $ipv4Piece || throw $fail();
                        ++$pointer;
                    }

                    $address[$pieceIndex] = $address[$pieceIndex] * 0x100 + $ipv4Piece;
                    ++$numbersSeen;
                    if (2 === $numbersSeen || 4 === $numbersSeen) {
                        ++$pieceIndex;
                    }
                }

                4 === $numbersSeen || throw $fail();

                break;
            }

            if (':' === $char($pointer)) {
                ++$pointer;
                null !== $char($pointer) || throw $fail();
            } elseif (null !== $char($pointer)) {
                throw $fail();
            }

            $address[$pieceIndex] = $value;
            ++$pieceIndex;
        }

        if (null !== $compress) {
            $swaps = $pieceIndex - $compress;
            $pieceIndex = 7;
            while (0 !== $pieceIndex && 0 < $swaps) {
                [$address[$pieceIndex], $address[$compress + $swaps - 1]] = [$address[$compress + $swaps - 1], $address[$pieceIndex]];
                --$pieceIndex;
                --$swaps;
            }
        } elseif (8 !== $pieceIndex) {
            throw $fail();
        }

        return $address;
    }

    /**
     * @see https://url.spec.whatwg.org/#concept-ipv6-serializer
     *
     * @param array<int, int> $address
     */
    private static function serializeIpv6(array $address): string
    {
        $compress = null;
        $longest = 1;
        for ($index = 0; $index < 8; ++$index) {
            $length = 0;
            while ($index + $length < 8 && 0 === $address[$index + $length]) {
                ++$length;
            }

            if ($length > $longest) {
                $longest = $length;
                $compress = $index;
            }
        }

        if (null === $compress) {
            return implode(':', array_map(dechex(...), $address));
        }

        return implode(':', array_map(dechex(...), array_slice($address, 0, $compress)))
            .'::'
            .implode(':', array_map(dechex(...), array_slice($address, $compress + $longest)));
    }

    /**
     * Percent-encodes C0 controls, non-ASCII bytes and the characters in the given set.
     *
     * @see https://url.spec.whatwg.org/#c0-control-percent-encode-set
     */
    private static function percentEncode(string $value, string $set): string
    {
        return (string) preg_replace_callback(
            '' === $set ? '/[^\x20-\x7E]/' : '/[^\x20-\x7E]|['.preg_quote($set, '/').']/',
            static fn (array $matches): string => '%'.strtoupper(bin2hex($matches[0])),
            $value
        );
    }

    private static function removeTabAndNewline(string $value): string
    {
        return str_replace(["\t", "\n", "\r"], '', $value);
    }

    /**
     * @see https://url.spec.whatwg.org/#single-dot-path-segment
     */
    private static function isSingleDotSegment(string $segment): bool
    {
        return '.' === $segment || '%2e' === strtolower($segment);
    }

    /**
     * @see https://url.spec.whatwg.org/#double-dot-path-segment
     */
    private static function isDoubleDotSegment(string $segment): bool
    {
        return in_array(strtolower($segment), ['..', '.%2e', '%2e.', '%2e%2e'], true);
    }
}
