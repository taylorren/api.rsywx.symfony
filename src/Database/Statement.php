<?php

namespace App\Database;

use PDO;
use PDOStatement;
use RuntimeException;

/**
 * Thin, non-nullable wrappers around PDO::prepare()/query().
 *
 * Both PDO methods are declared as returning `PDOStatement|false`. Every
 * connection in this project runs with ERRMODE_EXCEPTION, so a failure throws
 * instead of returning false; these helpers state that contract once so the
 * `|false` union does not have to be handled at each call site.
 */
final class Statement
{
    /**
     * @throws RuntimeException When PDO refuses to prepare the statement.
     */
    public static function prepare(PDO $pdo, string $sql): PDOStatement
    {
        $stmt = $pdo->prepare($sql);

        if ($stmt === false) {
            throw new RuntimeException('Failed to prepare SQL statement: ' . $sql);
        }

        return $stmt;
    }

    /**
     * @throws RuntimeException When PDO refuses to run the query.
     */
    public static function query(PDO $pdo, string $sql): PDOStatement
    {
        $stmt = $pdo->query($sql);

        if ($stmt === false) {
            throw new RuntimeException('Failed to run SQL query: ' . $sql);
        }

        return $stmt;
    }

    /**
     * Fetch the next row as an associative array, or null when exhausted.
     *
     * @return array<string, mixed>|null
     */
    public static function fetchRow(PDOStatement $stmt): ?array
    {
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        $normalizedRow = [];
        foreach ($row as $column => $value) {
            $normalizedRow[(string) $column] = $value;
        }

        return $normalizedRow;
    }

    /**
     * Iterate over the remaining rows as associative arrays.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public static function each(PDOStatement $stmt): \Generator
    {
        while (($row = self::fetchRow($stmt)) !== null) {
            yield $row;
        }
    }

    /**
     * Fetch every remaining row as an associative array.
     *
     * PDOStatement::fetchAll() is declared as returning a plain `array`, so
     * the row shape and the string column keys are lost. This helper rebuilds
     * them explicitly (column names are always strings) and skips anything
     * that is not a row array.
     *
     * @return list<array<string, mixed>>
     */
    public static function fetchAll(PDOStatement $stmt): array
    {
        $rows = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $normalizedRow = [];
            foreach ($row as $column => $value) {
                $normalizedRow[(string) $column] = $value;
            }

            $rows[] = $normalizedRow;
        }

        return $rows;
    }
}
