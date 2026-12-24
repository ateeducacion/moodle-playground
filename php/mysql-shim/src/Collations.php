<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Registers the MySQL collation names applications write in their SQL, so
 * that "COLLATE utf8mb4_bin" is valid for SQLite on both execution paths.
 *
 * Case-insensitive collations fold case for every script. Accents are not
 * folded: "a" and "á" stay different, unlike in MySQL's accent-insensitive
 * collations.
 */
final class Collations
{
    public const BINARY = [
        'utf8mb4_bin', 'utf8mb3_bin', 'utf8_bin', 'latin1_bin', 'ascii_bin',
    ];

    public const CASE_INSENSITIVE = [
        'utf8mb4_unicode_ci', 'utf8mb4_general_ci', 'utf8mb4_0900_ai_ci', 'utf8mb4_unicode_520_ci',
        'utf8mb3_unicode_ci', 'utf8mb3_general_ci', 'utf8_unicode_ci', 'utf8_general_ci',
        'latin1_swedish_ci', 'latin1_general_ci', 'ascii_general_ci',
    ];

    public static function register(\PDO $pdo): void
    {
        // PHP 8.4 moved the method to a class of its own, and 8.5 deprecates the old one.
        $define = $pdo instanceof \Pdo\Sqlite ? $pdo->createCollation(...) : $pdo->sqliteCreateCollation(...);
        foreach (self::BINARY as $name) {
            $define($name, 'strcmp');
        }
        foreach (self::CASE_INSENSITIVE as $name) {
            $define($name, [self::class, 'compareIgnoringCase']);
        }
    }

    public static function compareIgnoringCase(string $a, string $b): int
    {
        return strcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8'));
    }
}
