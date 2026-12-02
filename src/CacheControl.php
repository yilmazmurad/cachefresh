<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh;

/**
 * Immutable model of a Cache-Control field value (RFC 9111 §5.2).
 *
 * Parsing is lenient (unknown extensions are preserved, malformed members are
 * skipped); serialisation is strict and always produces a valid field value.
 * When a directive appears more than once, the first occurrence wins
 * (RFC 9111 §4.2.1).
 */
final readonly class CacheControl implements \Stringable
{
    /** Largest delta-seconds value a cache must handle; bigger values are clamped (RFC 9111 §1.2.2). */
    public const int MAX_DELTA_SECONDS = 2147483648;

    /** Directives whose argument is delta-seconds and must never be quoted when serialised. */
    private const array DELTA_DIRECTIVES = [
        'max-age', 's-maxage', 'max-stale', 'min-fresh', 'stale-while-revalidate', 'stale-if-error',
    ];

    /** Directives whose argument is a list of field names and should use the quoted-string form. */
    private const array FIELD_LIST_DIRECTIVES = ['no-cache', 'private'];

    private const string TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/';

    /**
     * @param array<string, string|true> $directives lower-cased directive names in original order
     */
    private function __construct(private array $directives)
    {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * Parses one or more Cache-Control field line values.
     *
     * @param string|list<string> $value
     */
    public static function parse(string|array $value): self
    {
        $directives = [];
        foreach (\is_array($value) ? $value : [$value] as $line) {
            foreach (self::splitMembers($line) as $member) {
                $parsed = self::parseMember($member);
                if (null === $parsed) {
                    continue;
                }
                [$name, $argument] = $parsed;
                if (!\array_key_exists($name, $directives)) {
                    $directives[$name] = $argument;
                }
            }
        }

        return new self($directives);
    }

    /**
     * Reads (and merges) the Cache-Control field(s) of a header array or {@see Headers} bag.
     *
     * @param Headers|array<string, string|int|list<string|int>> $headers
     */
    public static function fromHeaders(Headers|array $headers): self
    {
        return self::parse(Headers::from($headers)->values('cache-control'));
    }

    /**
     * Builds an instance from a PHP array.
     *
     * Values: true (flag), int (delta-seconds), string, or list<string> (field names).
     * A value of false or null omits the directive.
     *
     * @param array<string, bool|int|string|list<string>|null> $directives
     */
    public static function fromArray(array $directives): self
    {
        $instance = self::empty();
        foreach ($directives as $name => $value) {
            $instance = $instance->with($name, $value);
        }

        return $instance;
    }

    /**
     * Returns a copy with the directive set (replacing any previous value).
     *
     * @param bool|int|string|list<string>|null $value false/null remove the directive
     */
    public function with(string $name, bool|int|string|array|null $value = true): self
    {
        $name = strtolower(trim($name));
        if (1 !== preg_match(self::TOKEN, $name)) {
            throw new \InvalidArgumentException(\sprintf('Invalid Cache-Control directive name "%s".', $name));
        }

        if (false === $value || null === $value) {
            return $this->without($name);
        }

        if (\is_int($value)) {
            if ($value < 0) {
                throw new \InvalidArgumentException(\sprintf('Directive "%s" requires a non-negative integer, %d given.', $name, $value));
            }
            $value = (string) min($value, self::MAX_DELTA_SECONDS);
        } elseif (\is_array($value)) {
            $fields = [];
            foreach ($value as $field) {
                $field = strtolower(trim($field));
                if (1 !== preg_match(self::TOKEN, $field)) {
                    throw new \InvalidArgumentException(\sprintf('Invalid field name "%s" for directive "%s".', $field, $name));
                }
                $fields[$field] = true;
            }
            $value = [] === $fields ? true : implode(', ', array_keys($fields));
        } elseif (\is_string($value) && \in_array($name, self::DELTA_DIRECTIVES, true) && 1 !== preg_match('/^\d+$/', $value)) {
            throw new \InvalidArgumentException(\sprintf('Directive "%s" requires delta-seconds, "%s" given.', $name, $value));
        }

        $directives = $this->directives;
        $directives[$name] = $value;

        return new self($directives);
    }

    public function without(string $name): self
    {
        $directives = $this->directives;
        unset($directives[strtolower(trim($name))]);

        return new self($directives);
    }

    public function has(string $name): bool
    {
        return \array_key_exists(strtolower($name), $this->directives);
    }

    /**
     * Returns the raw argument (string), true for a directive without argument, or null when absent.
     */
    public function get(string $name): string|true|null
    {
        return $this->directives[strtolower($name)] ?? null;
    }

    /**
     * @return array<string, string|true>
     */
    public function toArray(): array
    {
        return $this->directives;
    }

    public function isEmpty(): bool
    {
        return [] === $this->directives;
    }

    /**
     * Reads a delta-seconds argument. Returns null when absent or invalid
     * (missing argument, non-digits, negative); clamps huge values to {@see MAX_DELTA_SECONDS}.
     */
    public function deltaSeconds(string $name): ?int
    {
        $value = $this->get($name);
        if (!\is_string($value) || 1 !== preg_match('/^\d+$/', $value)) {
            return null;
        }

        $value = ltrim($value, '0');
        if ('' === $value) {
            return 0;
        }
        if (\strlen($value) > 10 || (int) $value > self::MAX_DELTA_SECONDS) {
            return self::MAX_DELTA_SECONDS;
        }

        return (int) $value;
    }

    public function maxAge(): ?int
    {
        return $this->deltaSeconds('max-age');
    }

    public function sMaxAge(): ?int
    {
        return $this->deltaSeconds('s-maxage');
    }

    public function staleWhileRevalidate(): ?int
    {
        return $this->deltaSeconds('stale-while-revalidate');
    }

    public function staleIfError(): ?int
    {
        return $this->deltaSeconds('stale-if-error');
    }

    public function minFresh(): ?int
    {
        return $this->deltaSeconds('min-fresh');
    }

    /**
     * Request max-stale: null when absent, {@see MAX_DELTA_SECONDS} when given without a value
     * ("any staleness is acceptable").
     */
    public function maxStale(): ?int
    {
        $value = $this->get('max-stale');
        if (true === $value) {
            return self::MAX_DELTA_SECONDS;
        }

        return $this->deltaSeconds('max-stale');
    }

    public function noStore(): bool
    {
        return $this->has('no-store');
    }

    /**
     * True for the unqualified "no-cache" form, which forbids reuse without revalidation.
     */
    public function noCache(): bool
    {
        return true === $this->get('no-cache');
    }

    /**
     * Field names listed by the qualified form, e.g. no-cache="set-cookie".
     *
     * @return list<string>
     */
    public function noCacheFields(): array
    {
        return $this->fieldList('no-cache');
    }

    /**
     * True when the "private" directive is present (qualified or not).
     */
    public function isPrivate(): bool
    {
        return $this->has('private');
    }

    /**
     * @return list<string>
     */
    public function privateFields(): array
    {
        return $this->fieldList('private');
    }

    public function isPublic(): bool
    {
        return $this->has('public');
    }

    public function mustRevalidate(): bool
    {
        return $this->has('must-revalidate');
    }

    public function proxyRevalidate(): bool
    {
        return $this->has('proxy-revalidate');
    }

    public function mustUnderstand(): bool
    {
        return $this->has('must-understand');
    }

    public function noTransform(): bool
    {
        return $this->has('no-transform');
    }

    public function onlyIfCached(): bool
    {
        return $this->has('only-if-cached');
    }

    /**
     * RFC 8246 "immutable".
     */
    public function immutable(): bool
    {
        return $this->has('immutable');
    }

    public function withMaxAge(int $seconds): self
    {
        return $this->with('max-age', $seconds);
    }

    public function withSMaxAge(int $seconds): self
    {
        return $this->with('s-maxage', $seconds);
    }

    public function withPublic(): self
    {
        return $this->without('private')->with('public');
    }

    /**
     * @param list<string> $fields
     */
    public function withPrivate(array $fields = []): self
    {
        return $this->without('public')->with('private', $fields);
    }

    public function withNoStore(): self
    {
        return $this->with('no-store');
    }

    /**
     * @param list<string> $fields
     */
    public function withNoCache(array $fields = []): self
    {
        return $this->with('no-cache', $fields);
    }

    public function withMustRevalidate(): self
    {
        return $this->with('must-revalidate');
    }

    public function withImmutable(): self
    {
        return $this->with('immutable');
    }

    public function withStaleWhileRevalidate(int $seconds): self
    {
        return $this->with('stale-while-revalidate', $seconds);
    }

    public function withStaleIfError(int $seconds): self
    {
        return $this->with('stale-if-error', $seconds);
    }

    public function toString(): string
    {
        $members = [];
        foreach ($this->directives as $name => $value) {
            if (true === $value) {
                $members[] = $name;
                continue;
            }

            $needsQuotes = \in_array($name, self::FIELD_LIST_DIRECTIVES, true)
                || (!\in_array($name, self::DELTA_DIRECTIVES, true) && 1 !== preg_match(self::TOKEN, $value));

            $members[] = $needsQuotes
                ? $name.'="'.addcslashes($value, '"\\').'"'
                : $name.'='.$value;
        }

        return implode(', ', $members);
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * @return list<string>
     */
    private function fieldList(string $name): array
    {
        $value = $this->get($name);
        if (!\is_string($value)) {
            return [];
        }

        $fields = [];
        foreach (explode(',', $value) as $field) {
            $field = strtolower(trim($field));
            if ('' !== $field) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * Splits a field value on commas that are not inside a quoted-string.
     *
     * @return list<string>
     */
    private static function splitMembers(string $line): array
    {
        $members = [];
        $current = '';
        $inQuotes = false;
        $length = \strlen($line);

        for ($i = 0; $i < $length; ++$i) {
            $char = $line[$i];
            if ($inQuotes && '\\' === $char && $i + 1 < $length) {
                $current .= $char.$line[++$i];
                continue;
            }
            if ('"' === $char) {
                $inQuotes = !$inQuotes;
            } elseif (',' === $char && !$inQuotes) {
                $members[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        $members[] = $current;

        return array_values(array_filter(array_map('trim', $members), static fn (string $m): bool => '' !== $m));
    }

    /**
     * @return array{string, string|true}|null
     */
    private static function parseMember(string $member): ?array
    {
        $eq = strpos($member, '=');
        $name = strtolower(trim(false === $eq ? $member : substr($member, 0, $eq)));
        if (1 !== preg_match(self::TOKEN, $name)) {
            return null;
        }
        if (false === $eq) {
            return [$name, true];
        }

        $raw = trim(substr($member, $eq + 1));
        if (\strlen($raw) >= 2 && '"' === $raw[0] && '"' === $raw[-1]) {
            return [$name, (string) preg_replace('/\\\\(.)/s', '$1', substr($raw, 1, -1))];
        }
        if ('' === $raw || 1 !== preg_match(self::TOKEN, $raw)) {
            return null;
        }

        return [$name, $raw];
    }
}
