<?php

namespace App\Support;

/**
 * Typed accessors for values that come out of PDO rows, decoded JSON or the
 * cache — i.e. `array<string, mixed>` with no compile-time knowledge of what
 * each column actually contains.
 *
 * These helpers narrow `mixed` to a usable scalar with an explicit fallback, so
 * call sites stay free of `(int)`/`(string)` casts on `mixed` (which are never
 * type-safe) while the intent — "this column is a number" — is still clear.
 */
final class Row
{
    /**
     * @param array<string, mixed>|null $row
     */
    public static function int(?array $row, string $key, int $default = 0): int
    {
        return Cast::int($row[$key] ?? null) ?? $default;
    }

    /**
     * @param array<string, mixed>|null $row
     */
    public static function float(?array $row, string $key, ?float $default = null): ?float
    {
        return Cast::float($row[$key] ?? null) ?? $default;
    }

    /**
     * @param array<string, mixed>|null $row
     */
    public static function string(?array $row, string $key, ?string $default = null): ?string
    {
        return Cast::string($row[$key] ?? null) ?? $default;
    }

    /**
     * @param array<string, mixed>|null $row
     */
    public static function bool(?array $row, string $key, bool $default = false): bool
    {
        return Cast::bool($row[$key] ?? null) ?? $default;
    }

    /**
     * Nested associative value (e.g. a decoded JSON object).
     *
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    public static function map(?array $row, string $key): array
    {
        return Cached::record($row[$key] ?? null) ?? [];
    }

    /**
     * Nested list value (e.g. a decoded JSON array).
     *
     * @param array<string, mixed>|null $row
     * @return list<mixed>
     */
    public static function list(?array $row, string $key): array
    {
        $value = $row[$key] ?? null;

        return is_array($value) ? array_values($value) : [];
    }

    /**
     * The raw (unnarrowed) value of a key.
     *
     * @param array<string, mixed>|null $row
     */
    public static function raw(?array $row, string $key, mixed $default = null): mixed
    {
        return $row[$key] ?? $default;
    }
}
