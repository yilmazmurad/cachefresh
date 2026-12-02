<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh;

/**
 * Minimal case-insensitive, immutable header bag.
 *
 * Accepts the common PHP shapes: ['Name' => 'value'], ['Name' => ['v1', 'v2']]
 * (as returned by PSR-7 getHeaders()) or another Headers instance.
 */
final readonly class Headers
{
    /**
     * @param array<string, list<string>> $fields lower-cased names mapped to field line values
     */
    private function __construct(private array $fields)
    {
    }

    /**
     * @param self|array<string, string|int|list<string|int>> $headers
     */
    public static function from(self|array $headers): self
    {
        if ($headers instanceof self) {
            return $headers;
        }

        $fields = [];
        foreach ($headers as $name => $value) {
            $key = strtolower(trim((string) $name));
            foreach (\is_array($value) ? $value : [$value] as $line) {
                $fields[$key][] = trim((string) $line);
            }
        }

        return new self($fields);
    }

    public function has(string $name): bool
    {
        return isset($this->fields[strtolower($name)]);
    }

    /**
     * Returns the first field line value, or null when the field is absent.
     */
    public function first(string $name): ?string
    {
        return $this->fields[strtolower($name)][0] ?? null;
    }

    /**
     * Returns all field line values joined with ", " (RFC 9110 §5.3), or null when absent.
     */
    public function line(string $name): ?string
    {
        $values = $this->fields[strtolower($name)] ?? null;

        return null === $values ? null : implode(', ', $values);
    }

    /**
     * @return list<string>
     */
    public function values(string $name): array
    {
        return $this->fields[strtolower($name)] ?? [];
    }
}
