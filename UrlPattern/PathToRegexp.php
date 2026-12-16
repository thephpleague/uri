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

use function array_key_last;
use function array_shift;
use function count;
use function ctype_digit;
use function implode;
use function ord;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function sprintf;
use function str_contains;
use function str_split;
use function str_starts_with;
use function strlen;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * Implements the URLPattern tokenizer, pattern parser, pattern string
 * generator and regular expression generator.
 *
 * @see https://urlpattern.spec.whatwg.org/#tokenizing
 * @see https://urlpattern.spec.whatwg.org/#parsing-patterns
 *
 * @internal
 */
final class PathToRegexp
{
    public const FULL_WILDCARD_REGEXP = '.*';

    /** @var list<Token> */
    private array $tokens = [];
    private int $index = 0;
    /** @var list<Part> */
    private array $parts = [];
    private string $pendingFixedValue = '';
    private int $nextNumericName = 0;
    /** @var array<array-key, true> */
    private array $names = [];
    private readonly string $segmentWildcardRegexp;

    /**
     * @see https://urlpattern.spec.whatwg.org/#tokenize
     *
     * @throws SyntaxError
     *
     * @return list<Token>
     */
    public static function lex(string $input, bool $lenient = false): array
    {
        [$chars, $offsets] = self::codePoints($input);
        $length = count($chars);
        $tokens = [];
        $index = 0;

        $addError = static function (int $nextPosition, int $valuePosition, string $message) use (&$tokens, &$index, $chars, $offsets, $lenient): void {
            $lenient || throw new SyntaxError($message);
            $tokens[] = new Token(TokenType::InvalidChar, $chars[$valuePosition], $offsets[$index]);
            $index = $nextPosition;
        };

        while ($index < $length) {
            $char = $chars[$index];

            if ('*' === $char) {
                $tokens[] = new Token(TokenType::Asterisk, $char, $offsets[$index++]);
                continue;
            }

            if ('+' === $char || '?' === $char) {
                $tokens[] = new Token(TokenType::OtherModifier, $char, $offsets[$index++]);
                continue;
            }

            if ('\\' === $char) {
                if ($index === $length - 1) {
                    $addError($index + 1, $index, sprintf('Missing escaped character at %d.', $offsets[$index]));
                    continue;
                }

                $tokens[] = new Token(TokenType::EscapedChar, $chars[$index + 1], $offsets[$index]);
                $index += 2;
                continue;
            }

            if ('{' === $char) {
                $tokens[] = new Token(TokenType::Open, $char, $offsets[$index++]);
                continue;
            }

            if ('}' === $char) {
                $tokens[] = new Token(TokenType::Close, $char, $offsets[$index++]);
                continue;
            }

            if (':' === $char) {
                $nameStart = $index + 1;
                $namePosition = $nameStart;
                while ($namePosition < $length && self::isValidNameCodePoint($chars[$namePosition], $namePosition === $nameStart)) {
                    ++$namePosition;
                }

                if ($namePosition <= $nameStart) {
                    $addError($nameStart, $index, sprintf('Missing parameter name at %d.', $offsets[$index]));
                    continue;
                }

                $tokens[] = new Token(TokenType::Name, self::slice($chars, $nameStart, $namePosition - $nameStart), $offsets[$index]);
                $index = $namePosition;
                continue;
            }

            if ('(' === $char) {
                $depth = 1;
                $regexpStart = $index + 1;
                $regexpPosition = $regexpStart;
                $error = false;

                while ($regexpPosition < $length) {
                    $current = $chars[$regexpPosition];

                    if (!self::isAscii($current)) {
                        $addError($regexpStart, $index, sprintf('Invalid character in regular expression at %d.', $offsets[$regexpPosition]));
                        $error = true;
                        break;
                    }

                    if ($regexpPosition === $regexpStart && '?' === $current) {
                        $addError($regexpStart, $index, sprintf('Regular expression cannot start with "?" at %d.', $offsets[$regexpPosition]));
                        $error = true;
                        break;
                    }

                    if ('\\' === $current) {
                        if ($regexpPosition === $length - 1) {
                            $addError($regexpStart, $index, sprintf('Missing escaped character at %d.', $offsets[$regexpPosition]));
                            $error = true;
                            break;
                        }

                        if (!self::isAscii($chars[$regexpPosition + 1])) {
                            $addError($regexpStart, $index, sprintf('Invalid character in regular expression at %d.', $offsets[$regexpPosition + 1]));
                            $error = true;
                            break;
                        }

                        $regexpPosition += 2;
                        continue;
                    }

                    if (')' === $current) {
                        --$depth;
                        if (0 === $depth) {
                            ++$regexpPosition;
                            break;
                        }
                    } elseif ('(' === $current) {
                        ++$depth;
                        if ($regexpPosition === $length - 1 || '?' !== $chars[$regexpPosition + 1]) {
                            $addError($regexpStart, $index, sprintf('Capturing groups are not allowed at %d.', $offsets[$regexpPosition]));
                            $error = true;
                            break;
                        }
                    }

                    ++$regexpPosition;
                }

                if ($error) {
                    continue;
                }

                if (0 !== $depth) {
                    $addError($regexpStart, $index, sprintf('Unbalanced regular expression at %d.', $offsets[$index]));
                    continue;
                }

                $regexpLength = $regexpPosition - $regexpStart - 1;
                if (0 === $regexpLength) {
                    $addError($regexpStart, $index, sprintf('Missing regular expression at %d.', $offsets[$index]));
                    continue;
                }

                $tokens[] = new Token(TokenType::Regex, self::slice($chars, $regexpStart, $regexpLength), $offsets[$index]);
                $index = $regexpPosition;
                continue;
            }

            $tokens[] = new Token(TokenType::Char, $char, $offsets[$index++]);
        }

        $tokens[] = new Token(TokenType::End, '', strlen($input));

        return $tokens;
    }

    /**
     * @param Closure(string): string $encode
     */
    private function __construct(
        private readonly string $prefixes,
        private readonly Closure $encode,
        string $delimiter,
    ) {
        $this->segmentWildcardRegexp = self::segmentWildcardRegex($delimiter);
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#parse-a-pattern-string
     *
     * @param ?Closure(string): string $encode the encoding callback
     *
     * @throws SyntaxError
     *
     * @return list<Part>
     */
    public static function parse(
        string $input,
        string $delimiter = '',
        string $prefixes = '',
        ?Closure $encode = null,
    ): array {
        $parser = new self($prefixes, $encode ?? static fn (string $value): string => $value, $delimiter);
        $parser->tokens = self::lex($input);

        return $parser->parseTokens();
    }

    /**
     * @throws SyntaxError
     *
     * @return list<Part>
     */
    private function parseTokens(): array
    {
        $tokenCount = count($this->tokens);
        while ($this->index < $tokenCount) {
            $charToken = $this->tryConsume(TokenType::Char);
            $nameToken = $this->tryConsume(TokenType::Name);
            $regexpOrWildcardToken = $this->tryConsumeRegexpOrWildcard($nameToken);

            if (null !== $nameToken || null !== $regexpOrWildcardToken) {
                $prefix = $charToken->value ?? '';
                if ('' !== $prefix && $prefix !== $this->prefixes) {
                    $this->pendingFixedValue .= $prefix;
                    $prefix = '';
                }

                $this->maybeAddPartFromPendingFixedValue();
                $modifierToken = $this->tryConsumeModifier();
                $this->addPart($prefix, $nameToken, $regexpOrWildcardToken, '', $modifierToken);

                continue;
            }

            $fixedToken = $charToken ?? $this->tryConsume(TokenType::EscapedChar);
            if (null !== $fixedToken) {
                $this->pendingFixedValue .= $fixedToken->value;

                continue;
            }

            if (null !== $this->tryConsume(TokenType::Open)) {
                $prefix = $this->consumeText();
                $nameToken = $this->tryConsume(TokenType::Name);
                $regexpOrWildcardToken = $this->tryConsumeRegexpOrWildcard($nameToken);
                $suffix = $this->consumeText();
                $this->mustConsume(TokenType::Close);
                $modifierToken = $this->tryConsumeModifier();
                $this->addPart($prefix, $nameToken, $regexpOrWildcardToken, $suffix, $modifierToken);

                continue;
            }

            $this->maybeAddPartFromPendingFixedValue();
            $this->mustConsume(TokenType::End);
        }

        return $this->parts;
    }

    private function tryConsume(TokenType $type): ?Token
    {
        $token = $this->tokens[$this->index] ?? null;
        if (null === $token || $token->type !== $type) {
            return null;
        }

        ++$this->index;

        return $token;
    }

    private function tryConsumeModifier(): ?Token
    {
        return $this->tryConsume(TokenType::OtherModifier) ?? $this->tryConsume(TokenType::Asterisk);
    }

    private function tryConsumeRegexpOrWildcard(?Token $nameToken): ?Token
    {
        $token = $this->tryConsume(TokenType::Regex);
        if (null === $nameToken && null === $token) {
            return $this->tryConsume(TokenType::Asterisk);
        }

        return $token;
    }

    /**
     * @throws SyntaxError
     */
    private function mustConsume(TokenType $type): Token
    {
        $token = $this->tryConsume($type);
        if (null !== $token) {
            return $token;
        }

        $token = $this->tokens[$this->index];

        throw new SyntaxError(sprintf('Unexpected %s at %d, expected %s.', $token->type->name, $token->index, $type->name));
    }

    private function consumeText(): string
    {
        $result = '';
        while (null !== ($token = $this->tryConsume(TokenType::Char) ?? $this->tryConsume(TokenType::EscapedChar))) {
            $result .= $token->value;
        }

        return $result;
    }

    /**
     * @throws SyntaxError
     */
    private function maybeAddPartFromPendingFixedValue(): void
    {
        if ('' === $this->pendingFixedValue) {
            return;
        }

        $encodedValue = ($this->encode)($this->pendingFixedValue);
        $this->pendingFixedValue = '';
        $this->parts[] = new Part(PartType::Fixed, '', '', $encodedValue, '', Modifier::None);
    }

    /**
     * @throws SyntaxError
     */
    private function addPart(
        string $prefix,
        ?Token $nameToken,
        ?Token $regexpOrWildcardToken,
        string $suffix,
        ?Token $modifierToken,
    ): void {
        $modifier = match ($modifierToken?->value) {
            '?' => Modifier::Optional,
            '*' => Modifier::ZeroOrMore,
            '+' => Modifier::OneOrMore,
            default => Modifier::None,
        };

        if (null === $nameToken && null === $regexpOrWildcardToken && Modifier::None === $modifier) {
            $this->pendingFixedValue .= $prefix;

            return;
        }

        $this->maybeAddPartFromPendingFixedValue();

        if (null === $nameToken && null === $regexpOrWildcardToken) {
            if ('' !== $prefix) {
                $this->parts[] = new Part(PartType::Fixed, '', '', ($this->encode)($prefix), '', $modifier);
            }

            return;
        }

        $regexpValue = match (true) {
            null === $regexpOrWildcardToken => $this->segmentWildcardRegexp,
            TokenType::Asterisk === $regexpOrWildcardToken->type => self::FULL_WILDCARD_REGEXP,
            default => $regexpOrWildcardToken->value,
        };

        $type = PartType::Regex;
        if ($this->segmentWildcardRegexp === $regexpValue) {
            $type = PartType::SegmentWildcard;
            $regexpValue = '';
        } elseif (self::FULL_WILDCARD_REGEXP === $regexpValue) {
            $type = PartType::FullWildcard;
            $regexpValue = '';
        }

        $name = $nameToken->value ?? $this->nextNumericName++;
        !isset($this->names[$name]) || throw new SyntaxError(sprintf('Duplicate name "%s".', $name));
        $this->names[$name] = true;

        $this->parts[] = new Part($type, $name, ($this->encode)($prefix), $regexpValue, ($this->encode)($suffix), $modifier);
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#generate-a-pattern-string
     *
     * @param list<Part> $parts
     */
    public static function generatePatternString(array $parts, string $delimiter = '', string $prefixes = ''): string
    {
        $result = '';
        $lastIndex = count($parts) - 1;
        foreach ($parts as $index => $part) {
            $previousPart = $parts[$index - 1] ?? null;
            $nextPart = $index < $lastIndex ? $parts[$index + 1] : null;

            if (PartType::Fixed === $part->type) {
                $result .= Modifier::None === $part->modifier
                    ? self::escapePatternString($part->value)
                    : '{'.self::escapePatternString($part->value).'}'.$part->modifier->value;

                continue;
            }

            $customName = !ctype_digit(((string) $part->name)[0]);
            $needsGrouping = '' !== $part->suffix
                || ('' !== $part->prefix && $prefixes !== $part->prefix);

            if (
                !$needsGrouping
                && $customName
                && PartType::SegmentWildcard === $part->type
                && Modifier::None === $part->modifier
                && null !== $nextPart
                && '' === $nextPart->prefix
                && '' === $nextPart->suffix
            ) {
                $needsGrouping = PartType::Fixed === $nextPart->type
                    ? self::isValidNameCodePoint(self::firstCodePoint($nextPart->value), false)
                    : ctype_digit(((string) $nextPart->name)[0]);
            }

            if (
                !$needsGrouping
                && '' === $part->prefix
                && null !== $previousPart
                && PartType::Fixed === $previousPart->type
                && '' !== $prefixes
                && self::lastCodePoint($previousPart->value) === $prefixes
            ) {
                $needsGrouping = true;
            }

            if ($needsGrouping) {
                $result .= '{';
            }

            $result .= self::escapePatternString($part->prefix);

            if ($customName) {
                $result .= ':'.$part->name;
            }

            if (PartType::Regex === $part->type) {
                $result .= '('.$part->value.')';
            } elseif (PartType::SegmentWildcard === $part->type && !$customName) {
                $result .= '('.self::segmentWildcardRegex($delimiter).')';
            } elseif (PartType::FullWildcard === $part->type) {
                $result .= (
                    !$customName
                    && (
                        null === $previousPart
                        || PartType::Fixed === $previousPart->type
                        || Modifier::None !== $previousPart->modifier
                        || $needsGrouping
                        || '' !== $part->prefix
                    )
                ) ? '*' : '('.self::FULL_WILDCARD_REGEXP.')';
            }

            if (
                PartType::SegmentWildcard === $part->type
                && $customName
                && '' !== $part->suffix
                && self::isValidNameCodePoint(self::firstCodePoint($part->suffix), false)
            ) {
                $result .= '\\';
            }

            $result .= self::escapePatternString($part->suffix);

            if ($needsGrouping) {
                $result .= '}';
            }

            $result .= $part->modifier->value;
        }

        return $result;
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#generate-a-regular-expression-and-name-list
     *
     * @param list<Part> $parts
     */
    public static function partsToRegexp(array $parts, string $delimiter = ''): string
    {
        $result = '^';
        foreach ($parts as $part) {
            if (PartType::Fixed === $part->type) {
                $result .= Modifier::None === $part->modifier
                    ? self::escapeString($part->value)
                    : '(?:'.self::escapeString($part->value).')'.$part->modifier->value;

                continue;
            }

            $regexValue = match ($part->type) {
                PartType::SegmentWildcard => self::pcreSegmentWildcardRegex($delimiter),
                PartType::FullWildcard => self::FULL_WILDCARD_REGEXP,
                default => self::toPcre($part->value),
            };

            if ('' === $part->prefix && '' === $part->suffix) {
                $result .= (Modifier::None === $part->modifier || Modifier::Optional === $part->modifier)
                    ? '('.$regexValue.')'.$part->modifier->value
                    : '((?:'.$regexValue.')'.$part->modifier->value.')';

                continue;
            }

            $prefix = self::escapeString($part->prefix);
            $suffix = self::escapeString($part->suffix);
            if (Modifier::None === $part->modifier || Modifier::Optional === $part->modifier) {
                $result .= '(?:'.$prefix.'('.$regexValue.')'.$suffix.')'.$part->modifier->value;

                continue;
            }

            $result .= '(?:'.$prefix.'((?:'.$regexValue.')(?:'.$suffix.$prefix.'(?:'.$regexValue.'))*)'.$suffix.')';
            if (Modifier::ZeroOrMore === $part->modifier) {
                $result .= '?';
            }
        }

        return $result.'$';
    }

    /**
     * Adds the PCRE delimiters, a tilde inside the regular expression is escaped.
     */
    public static function delimit(string $regexp): string
    {
        return '~'.preg_replace('/\\\\.(*SKIP)(*FAIL)|~/s', '\~', $regexp).'~';
    }

    /**
     * Tells whether the regular expression is a valid ECMAScript regular expression
     * using the "v" flag which can be used by PCRE.
     */
    public static function isValidRegexp(string $regexp): bool
    {
        if (1 === preg_match('/
            \\\\[^dDwWsSbBfnrtvcxupPk0-9\^$\\\\.*+?()\[\]{}|\/]      # escape sequences unknown to ECMAScript outside a character class
            | \(\?(?![:=!]|<[=!]|<[\p{L}_$][\p{L}\p{N}_$]*>)     # group constructs unknown to ECMAScript
            | (?<!\\\\)[*+?}][+]                                  # possessive quantifiers
        /xu', self::stripCharacterClasses($regexp))) {
            return false;
        }

        set_error_handler(static fn (): bool => true);
        try {
            return false !== preg_match(self::delimit($regexp).'u', '');
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Converts the ECMAScript "v" flag character classes (nested classes,
     * subtraction and intersection) into their PCRE equivalent.
     */
    private static function toPcre(string $regexp): string
    {
        $length = strlen($regexp);
        $result = '';
        $i = 0;
        while ($i < $length) {
            $char = $regexp[$i];
            if ('\\' === $char) {
                $result .= substr($regexp, $i, 2);
                $i += 2;
                continue;
            }

            if ('[' !== $char) {
                $result .= $char;
                ++$i;
                continue;
            }

            $end = self::classEnd($regexp, $i);
            $class = substr($regexp, $i, $end - $i + 1);
            $content = substr($class, 1, -1);
            $result .= (str_contains($content, '[') || str_contains($content, '--') || str_contains($content, '&&'))
                ? self::translateClass($class)
                : $class;
            $i = $end + 1;
        }

        return $result;
    }

    /**
     * Returns the index of the closing bracket of the class starting at $start.
     */
    private static function classEnd(string $regexp, int $start): int
    {
        $length = strlen($regexp);
        $depth = 0;
        for ($i = $start; $i < $length; ++$i) {
            $char = $regexp[$i];
            if ('\\' === $char) {
                ++$i;
                continue;
            }

            if ('[' === $char) {
                ++$depth;
                continue;
            }

            if (']' === $char && 0 === --$depth) {
                return $i;
            }
        }

        return $length - 1;
    }

    private static function translateClass(string $class): string
    {
        $content = substr($class, 1, -1);
        $negated = str_starts_with($content, '^');
        if ($negated) {
            $content = substr($content, 1);
        }

        /** @var list<array{plain: string, nested: list<string>}> $operands */
        $operands = [];
        $operators = [];
        $operand = ['plain' => '', 'nested' => []];
        $length = strlen($content);
        for ($i = 0; $i < $length; ++$i) {
            $char = $content[$i];
            if ('\\' === $char) {
                $operand['plain'] .= substr($content, $i, 2);
                ++$i;
                continue;
            }

            if ('[' === $char) {
                $end = self::classEnd($content, $i);
                $operand['nested'][] = self::translateClass(substr($content, $i, $end - $i + 1));
                $i = $end;
                continue;
            }

            $pair = substr($content, $i, 2);
            if ('--' === $pair || '&&' === $pair) {
                $operands[] = $operand;
                $operators[] = $pair;
                $operand = ['plain' => '', 'nested' => []];
                ++$i;
                continue;
            }

            $operand['plain'] .= $char;
        }

        $operands[] = $operand;
        $expressions = [];
        foreach ($operands as ['plain' => $plain, 'nested' => $alternatives]) {
            if ('' !== $plain) {
                $alternatives[] = '['.$plain.']';
            }

            $expressions[] = 1 === count($alternatives) ? $alternatives[0] : '(?:'.implode('|', $alternatives).')';
        }

        $expression = array_shift($expressions);
        if ([] !== $expressions) {
            $assertions = '';
            foreach ($expressions as $index => $operandExpression) {
                $assertions .= ('--' === $operators[$index] ? '(?!' : '(?=').$operandExpression.')';
            }

            $expression = '(?:'.$assertions.$expression.')';
        }

        return $negated ? '(?:(?!'.$expression.')[\\s\\S])' : $expression;
    }

    private static function stripCharacterClasses(string $regexp): string
    {
        return (string) preg_replace('/(?<!\\\\)\[(?:\\\\.|[^\]\\\\])*\]/s', '[]', $regexp);
    }

    public static function segmentWildcardRegex(string $delimiter): string
    {
        return '[^'.self::escapeString($delimiter).']+?';
    }

    private static function pcreSegmentWildcardRegex(string $delimiter): string
    {
        return '' === $delimiter ? '[\s\S]+?' : self::segmentWildcardRegex($delimiter);
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#is-a-valid-name-code-point
     */
    public static function isValidNameCodePoint(string $char, bool $first): bool
    {
        if ('' === $char) {
            return false;
        }

        return $first
            ? 1 === preg_match('/^[\p{L}\p{Nl}_$\x{1885}\x{1886}\x{2118}\x{212E}\x{309B}\x{309C}]$/u', $char)
            : 1 === preg_match('/^[\p{L}\p{Nl}\p{Mn}\p{Mc}\p{Nd}\p{Pc}$\x{1885}\x{1886}\x{2118}\x{212E}\x{309B}\x{309C}\x{00B7}\x{0387}\x{1369}-\x{1371}\x{19DA}\x{200C}\x{200D}]$/u', $char);
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#escape-a-pattern-string
     */
    public static function escapePatternString(string $value): string
    {
        return (string) preg_replace('/([+*?:{}()\\\\])/', '\\\\$1', $value);
    }

    /**
     * @see https://urlpattern.spec.whatwg.org/#escape-a-regexp-string
     */
    public static function escapeString(string $value): string
    {
        return (string) preg_replace('/([.+*?^${}()[\]|\/\\\\])/', '\\\\$1', $value);
    }

    private static function isAscii(string $char): bool
    {
        return 1 === strlen($char) && ord($char) <= 0x7f;
    }

    /**
     * @return array{0: list<string>, 1: list<int>}
     */
    private static function codePoints(string $input): array
    {
        if (false === preg_match_all('/./su', $input, $matches, PREG_OFFSET_CAPTURE)) {
            $chars = '' === $input ? [] : str_split($input);
            $offsets = [];
            foreach ($chars as $offset => $char) {
                $offsets[] = $offset;
            }

            return [$chars, $offsets];
        }

        $chars = [];
        $offsets = [];
        foreach ($matches[0] as [$char, $offset]) {
            $chars[] = $char;
            $offsets[] = $offset;
        }

        return [$chars, $offsets];
    }

    /**
     * @param list<string> $chars
     */
    private static function slice(array $chars, int $start, int $length): string
    {
        $result = [];
        for ($i = $start, $end = $start + $length; $i < $end; ++$i) {
            $result[] = $chars[$i];
        }

        return implode('', $result);
    }

    private static function firstCodePoint(string $value): string
    {
        return 1 === preg_match('/^./su', $value, $matches) ? $matches[0] : ($value[0] ?? '');
    }

    private static function lastCodePoint(string $value): string
    {
        $chars = self::codePoints($value)[0];

        return [] === $chars ? '' : $chars[array_key_last($chars)];
    }
}
