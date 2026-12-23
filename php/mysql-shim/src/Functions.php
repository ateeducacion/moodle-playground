<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * SQL functions that MySQL has and SQLite lacks, or does differently, and
 * that are needed on both execution paths.
 */
final class Functions
{
    public static function register(\PDO $pdo): void
    {
        // SQLite folds only ASCII; MySQL folds every script.
        $pdo->sqliteCreateFunction('lower', [self::class, 'lower'], 1, \PDO::SQLITE_DETERMINISTIC);
        $pdo->sqliteCreateFunction('upper', [self::class, 'upper'], 1, \PDO::SQLITE_DETERMINISTIC);
        // SQLite has no XOR operator: the rewriter turns "a ^ b" into this call.
        $pdo->sqliteCreateFunction('bitxor', [self::class, 'bitxor'], 2, \PDO::SQLITE_DETERMINISTIC);
        // How MySQL compares a value with a string that holds a number: see the rewriter.
        $pdo->sqliteCreateFunction('mysql_compare', [self::class, 'compare'], 3, \PDO::SQLITE_DETERMINISTIC);
        // LIKE pattern ESCAPE 'x', for a pattern that is not a literal: see the rewriter.
        $pdo->sqliteCreateFunction('like_escape', [self::class, 'likeEscape'], 2, \PDO::SQLITE_DETERMINISTIC);
        // MATCH (columns) AGAINST (words): see the rewriter.
        $pdo->sqliteCreateFunction('fulltext_match', [self::class, 'fulltextMatch'], -1, \PDO::SQLITE_DETERMINISTIC);
        // SQLite's GROUP_CONCAT cannot take DISTINCT and a separator together.
        $pdo->sqliteCreateAggregate('group_concat_distinct', [self::class, 'collectDistinct'], [self::class, 'joinDistinct']);
    }

    public static function lower(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return function_exists('mb_strtolower') ? mb_strtolower((string) $value, 'UTF-8') : strtolower((string) $value);
    }

    public static function upper(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return function_exists('mb_strtoupper') ? mb_strtoupper((string) $value, 'UTF-8') : strtoupper((string) $value);
    }

    /**
     * Aggregate step of group_concat_distinct(value, separator [, order]).
     *
     * @param array{values: array<string, true>, separator: string, order: string}|null $context
     *
     * @return array{values: array<string, true>, separator: string, order: string}
     */
    public static function collectDistinct(?array $context, int $row, mixed $value, mixed $separator = ',', mixed $order = ''): array
    {
        $context ??= ['values' => [], 'separator' => (string) $separator, 'order' => strtoupper((string) $order)];
        if ($value !== null) {
            $context['values'][(string) $value] = true;
        }

        return $context;
    }

    /**
     * Aggregate result of group_concat_distinct(): NULL for no values, like GROUP_CONCAT.
     *
     * @param array{values: array<string, true>, separator: string, order: string}|null $context
     */
    public static function joinDistinct(?array $context, int $rows): ?string
    {
        if ($context === null || $context['values'] === []) {
            return null;
        }
        $values = array_map('strval', array_keys($context['values']));
        if ($context['order'] !== '') {
            usort($values, static fn (string $a, string $b): int => is_numeric($a) && is_numeric($b)
                ? $a <=> $b
                : Collations::compareIgnoringCase($a, $b));
            if ($context['order'] === 'DESC') {
                $values = array_reverse($values);
            }
        }

        return implode($context['separator'], $values);
    }

    /**
     * Three-way comparison with MySQL's rule: two strings compare as strings, and
     * anything else compares as numbers, reading a number from the start of a string.
     *
     * SQLite instead ranks every number below every string when neither side is a column.
     *
     * The left value arrives as text together with its SQLite type, because PDO passes
     * integers to functions in 32 bits before PHP 8.4.
     *
     * @param string|null $value The left value, cast to text.
     * @param string|null $type  What typeof() says about it.
     */
    public static function compare(?string $value, ?string $type, mixed $other): ?int
    {
        if ($value === null || $other === null) {
            return null;
        }
        $other = (string) $other;
        if ($type === 'text' || $type === 'blob') {
            return strcmp($value, $other) <=> 0;
        }

        return self::number($value) <=> self::number($other);
    }

    private static function number(string $value): int|float
    {
        if (preg_match('~^\s*-?\d{1,18}\s*$~D', $value) === 1) {
            return (int) $value;
        }

        return (float) $value;
    }

    /**
     * A LIKE pattern written for another escape character, as the same pattern written for
     * the backslash, which is the only escape character the translator knows.
     */
    public static function likeEscape(mixed $pattern, mixed $escape): ?string
    {
        if ($pattern === null || $escape === null) {
            return null;
        }
        [$pattern, $escape] = [(string) $pattern, (string) $escape];
        $out = '';
        for ($i = 0, $length = strlen($pattern); $i < $length; ++$i) {
            $char = $pattern[$i];
            if ($char === $escape && $i + 1 < $length) {
                $out .= '\\' . $pattern[++$i];
            } elseif ($char === '\\') {
                $out .= '\\\\';
            } else {
                $out .= $char;
            }
        }

        return $out;
    }

    /**
     * A stand-in for MySQL full-text search: how many times the words of the query appear
     * in the columns, as whole words or as the start of one, whatever their case.
     *
     * In boolean mode a word marked "+" must appear and one marked "-" must not; quoted
     * phrases must appear as written. There are no stop words, no minimum word length and
     * no relevance weighting: the result only says whether a row matches and roughly how well.
     */
    public static function fulltextMatch(mixed $query, mixed $mode, mixed ...$columns): float
    {
        $text = self::fold(implode(' ', array_map('strval', array_filter($columns, static fn (mixed $c): bool => $c !== null))));
        $boolean = $mode === 'BOOLEAN';
        preg_match_all('~([+\-]?)(?:"([^"]*)"|([\p{L}\p{N}_\x27]+)\*?)~u', self::fold((string) $query), $terms, PREG_SET_ORDER);

        $score = 0.0;
        foreach ($terms as $term) {
            $sign = $boolean ? $term[1] : '';
            $phrase = ($term[2] ?? '') !== '' ? $term[2] : ($term[3] ?? '');
            if ($phrase === '') {
                continue;
            }
            $found = preg_match_all('~(?<![\p{L}\p{N}_])' . preg_quote($phrase, '~') . '~u', $text);
            if ($sign === '-') {
                if ($found > 0) {
                    return 0.0;
                }
                continue;
            }
            if ($sign === '+' && $found === 0) {
                return 0.0;
            }
            $score += $found;
        }

        return $score;
    }

    private static function fold(string $text): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }

    /**
     * Bitwise XOR. Takes and returns text for the same 32-bit reason.
     */
    public static function bitxor(mixed $a, mixed $b): ?string
    {
        if ($a === null || $b === null) {
            return null;
        }

        return (string) ((int) $a ^ (int) $b);
    }
}
