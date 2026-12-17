<?php

namespace App\Support;

/**
 * Turns the untyped value returned by the cache backend into a usable array.
 *
 * The cache stores whatever the model handed it (JSON blobs on the filesystem
 * fallback, raw values in APCu), so a read is `mixed` by nature. Rather than
 * letting that `mixed` leak into every model, cache hits are validated here:
 * an unexpected payload is treated as a miss instead of exploding later on an
 * illegal offset access.
 */
final class Cached
{
    /**
     * Normalise a cached list of rows.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $rows = [];
        foreach ($value as $row) {
            $normalized = self::record($row);
            if ($normalized !== null) {
                $rows[] = $normalized;
            }
        }

        return $rows;
    }

    /**
     * Normalise a single cached associative array.
     *
     * @return array<string, mixed>|null
     */
    public static function record(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[(string) $key] = $item;
        }

        return $normalized;
    }
}
