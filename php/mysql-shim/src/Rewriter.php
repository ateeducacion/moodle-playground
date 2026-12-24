<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Rewrites the few MySQL constructs that neither SQLite nor the translator
 * accepts into an equivalent that the translator does accept, and leaves the
 * expressions to Expressions.
 *
 * It works on the skeleton, so it never looks inside string literals, and it
 * returns the statement untouched unless one of the constructs is present.
 */
final class Rewriter
{
    /** A cheap test for the constructs that this class rewrites by itself. */
    private const TRIGGER = '~18446744073709551615|\^|\bGROUP_CONCAT\s*\(|\bPOSITION\s*\(|\bCOLLATE\b|\bESCAPE\b|\bAGAINST\b~i';

    /** The statements that have expressions. Never a table definition: a schema must not depend on our functions. */
    private const STATEMENT = '~^\s*(?:\(|(SELECT|DELETE|WITH|(INSERT|REPLACE|UPDATE))\b)~i';

    /**
     * A cheap test for what Expressions may change: anything but plain columns compared
     * with literals. It may be wrong only by saying yes.
     */
    private const EXPRESSIONS = '~^\s*\(|<=>|\|\||&&|!(?!=)|[/%&|^+]|<<|>>'
        . '|\*(?!\s*(?:FROM\b|[,)]|$))|[\w`)?]\s*-|-\s*[^\d\s.]'
        . '|\b(?:DIV|MOD|HAVING|WITH|UNION|EXCEPT|INTERSECT|CASE|NULLIF|STRAIGHT_JOIN)\b'
        // A subquery in FROM: its columns may be computed.
        . '|(?:\b(?:FROM|JOIN)|,|\()\s*\(\s*SELECT\b'
        // The result of a call, a string or a number on the left.
        . '|(?:[)?]|\bEND|(?<![\w`.])\d+(?:\.\d*)?|\bNULL|\bTRUE|\bFALSE|_bin|_ci)\s*(?:[<>=]|!=|(?:NOT\s+)?(?:IN|BETWEEN)\b)'
        // A string on the left of a call, and a number that a text column may be compared with.
        . '|(?:[<>]=?|\bBETWEEN(?:\s+\S+\s+AND)?)\s*[-\d.]|(?:[<>=]|\bBETWEEN(?:\s+\S+\s+AND)?)\s*(?:`?\w+`?\s*)?\(~i';

    /** What a statement that writes has when a value may need rounding: decimals or an expression. */
    private const ROUNDED = '~\d\.\d|\.\d|\bSELECT\b|[=,(]\s*(?!VALUES\b)[A-Za-z_]\w*\s*\(|=\s*\(~i';

    /** A string literal in the numbered skeleton: NUL, its index, NUL. */
    private const LITERAL = '\x00\d+\x00';

    /** What can stand on either side of an operator: a group, a call, a name, a number or a literal. */
    private const OPERAND = '(?:(?:[A-Za-z_][A-Za-z0-9_$]*\s*)?(\((?:[^()]++|(?-1))*+\))|[A-Za-z0-9_$.`]+|\x00\d+\x00)';

    /** Words that can come right before an expression and are not part of it. */
    private const KEYWORDS = [
        'SELECT' => true, 'DISTINCT' => true, 'ALL' => true, 'WHERE' => true, 'AND' => true, 'OR' => true, 'NOT' => true,
        'ON' => true, 'WHEN' => true, 'THEN' => true, 'ELSE' => true, 'CASE' => true, 'HAVING' => true, 'BY' => true,
        'SET' => true, 'VALUES' => true, 'IN' => true, 'AS' => true, 'FROM' => true, 'LIKE' => true, 'BETWEEN' => true,
        'IS' => true, 'LIMIT' => true, 'OFFSET' => true, 'RETURN' => true, 'UNION' => true, 'EXISTS' => true, 'JOIN' => true,
    ];

    /**
     * @param Schema|null $schema        Tells the type of a column. Without it, only what the statement says is known.
     * @param bool        $roundIntegers See Expressions::rewrite().
     */
    public static function rewrite(string $sql, ScannedSql $scan, ?Schema $schema = null, bool $roundIntegers = false): string
    {
        $skeleton = $scan->skeleton;
        $constructs = preg_match(self::TRIGGER, $skeleton) === 1;
        $expressions = ($roundIntegers && !str_contains($skeleton, '/*!')) || self::hasExpressions($scan);
        if ((!$constructs && !$expressions) || !$scan->terminated || str_contains($skeleton, "\0")) {
            return $sql;
        }
        $parts = explode('?', $skeleton);
        if (count($parts) !== count($scan->literals) + 1) {
            // A placeholder that is not a literal: the numbering would be wrong.
            return $sql;
        }

        $numbered = $parts[0];
        foreach ($scan->literals as $i => $literal) {
            $numbered .= "\0" . $i . "\0" . $parts[$i + 1];
        }

        $literals = $scan->literals;
        $rewritten = $constructs ? self::constructs($numbered, $literals) : $numbered;
        if ($expressions) {
            $rewritten = Expressions::rewrite($rewritten, $literals, $schema, $roundIntegers);
        }
        if ($constructs) {
            $rewritten = self::bitwiseXor($rewritten);
        }
        if ($rewritten === $numbered) {
            return $sql;
        }

        return (string) preg_replace_callback(
            '~' . self::LITERAL . '~',
            static fn (array $m): string => SqlScanner::quote($literals[(int) substr($m[0], 1, -1)]),
            $rewritten,
        );
    }

    /** Whether a statement may have something for Expressions to change. */
    public static function hasExpressions(ScannedSql $scan): bool
    {
        // What an executable comment holds is code or not depending on the version: leave it to the translator.
        if (preg_match(self::STATEMENT, $scan->skeleton, $statement) !== 1 || str_contains($scan->skeleton, '/*!')) {
            return false;
        }
        if (preg_match(self::EXPRESSIONS, $scan->skeleton) === 1) {
            return true;
        }
        $writes = isset($statement[2]);
        if ($writes && preg_match(self::ROUNDED, $scan->skeleton) === 1) {
            return true;
        }
        foreach ($scan->literals as $literal) {
            if (PassthroughPolicy::changesAsDate($literal) || ($writes && preg_match('~^-?\d*\.\d+$~D', $literal) === 1)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $literals Changed in place when a pattern is rewritten. */
    private static function constructs(string $sql, array &$literals): string
    {
        // LIKE 'a|%' ESCAPE '|' becomes LIKE 'a\%': the backslash is the only escape the translator knows.
        $sql = (string) preg_replace_callback(
            '~\bLIKE\s+\x00(\d+)\x00(\s+COLLATE\s+[A-Za-z0-9_]+)?\s+ESCAPE\s*\x00(\d+)\x00~i',
            static function (array $m) use (&$literals): string {
                $escape = $literals[(int) $m[3]];
                if ($escape === '\\' || strlen($escape) !== 1) {
                    return $m[0];
                }
                $literals[(int) $m[1]] = Functions::likeEscape($literals[(int) $m[1]], $escape);

                return 'LIKE ' . "\0" . $m[1] . "\0" . $m[2];
            },
            $sql,
        );
        // A pattern that is only known when the statement runs is converted then.
        $sql = (string) preg_replace_callback(
            '~\bLIKE\s+(' . self::OPERAND . ')(\s+COLLATE\s+[A-Za-z0-9_]+)?\s+ESCAPE\s*(\x00(\d+)\x00)~i',
            static function (array $m) use ($literals): string {
                $escape = $literals[(int) $m[5]];
                if ($escape === '\\' || strlen($escape) !== 1) {
                    return $m[0];
                }

                return 'LIKE like_escape(' . $m[1] . ', ' . $m[4] . ')' . $m[3];
            },
            $sql,
        );

        // MySQL's "no limit": more than SQLite's 64-bit integer can hold.
        $sql = (string) preg_replace('~(?<![0-9])18446744073709551615(?![0-9])~', '9223372036854775807', $sql);

        // The translator adds ESCAPE '\' to every LIKE; an explicit one would be a second clause.
        $sql = (string) preg_replace_callback(
            '~\bESCAPE\s*\x00(\d+)\x00~i',
            static fn (array $m): string => $literals[(int) $m[1]] === '\\' ? '' : $m[0],
            $sql,
        );

        // A binary collation on the pattern is how MySQL asks for a case-sensitive match.
        $sql = (string) preg_replace('~\bLIKE\s+(' . self::OPERAND . ')\s+COLLATE\s+[A-Za-z0-9]+_bin\b~i', 'LIKE BINARY $1', $sql);
        $sql = (string) preg_replace_callback(
            '~\bCOLLATE\s+[A-Za-z0-9]+_bin\s+(NOT\s+)?REGEXP\b~i',
            static fn (array $m): string => (isset($m[1]) ? 'NOT ' : '') . 'REGEXP BINARY',
            $sql,
        );

        $sql = self::fulltext($sql);

        // POSITION(a IN b) is LOCATE(a, b).
        $sql = self::eachCall($sql, 'POSITION', static function (string $arguments): ?string {
            $in = self::topLevel($arguments, '~\bIN\b~i');

            return $in === null ? null : 'LOCATE(' . substr($arguments, 0, $in) . ',' . substr($arguments, $in + 2) . ')';
        });

        // GROUP_CONCAT(x ORDER BY y SEPARATOR s) is SQLite's GROUP_CONCAT(x, s ORDER BY y).
        $sql = self::eachCall($sql, 'GROUP_CONCAT', static function (string $arguments) use ($literals): ?string {
            if (preg_match('~^\s*DISTINCT\s~i', $arguments) === 1) {
                return self::groupConcatDistinct($arguments, $literals);
            }
            $separator = self::topLevel($arguments, '~\s+SEPARATOR\s+~i', $length);
            $end = $separator ?? strlen($arguments);
            $order = self::topLevel(substr($arguments, 0, $end), '~\s+ORDER\s+BY\s~i');
            $value = substr($arguments, 0, $order ?? $end);
            $joined = self::joinValues($value);
            if ($separator === null && $joined === $value) {
                return null;
            }
            $ordering = $order === null ? '' : substr($arguments, $order, $end - $order);

            return 'GROUP_CONCAT(' . $joined . ', ' . ($separator === null ? "','" : substr($arguments, $separator + $length)) . $ordering . ')';
        });

        return $sql;
    }

    /** GROUP_CONCAT(a, b) joins the values of each row first. In SQLite the second one is the separator. */
    private static function joinValues(string $values): string
    {
        return self::topLevel($values, '~,~') === null ? $values : 'CONCAT(' . trim($values) . ')';
    }

    /** SQLite has no XOR operator. */
    private static function bitwiseXor(string $sql): string
    {
        return (string) preg_replace_callback(
            '~(' . self::OPERAND . ')\s*\^\s*(' . self::OPERAND . ')~',
            static function (array $m): string {
                [$left, $right, $keyword] = [$m[1], $m[3], ''];
                // "SELECT (a) ^ (b)": the word before the group is not a function name.
                if (preg_match('~^([A-Za-z_]+)(\s*)(\(.*)$~s', $left, $call) === 1 && isset(self::KEYWORDS[strtoupper($call[1])])) {
                    [$keyword, $left] = [$call[1] . ($call[2] === '' ? ' ' : $call[2]), $call[3]];
                } elseif (isset(self::KEYWORDS[strtoupper($left)])) {
                    return $m[0];
                }

                // As text both ways: PDO passes integers to functions in 32 bits before PHP 8.4.
                return $keyword . 'CAST(bitxor(CAST(' . $left . ' AS CHAR), CAST(' . $right . ' AS CHAR)) AS SIGNED)';
            },
            $sql,
        );
    }

    /**
     * MATCH (a, b) AGAINST (words [IN BOOLEAN MODE]) becomes a call to our fulltext_match().
     */
    private static function fulltext(string $sql): string
    {
        $offset = 0;
        while (preg_match('~\bMATCH\s*\(~i', $sql, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1];
            $open = $start + strlen($match[0][0]);
            $offset = $open;
            $close = self::closing($sql, $open);
            if ($close === null || preg_match('~\G\s*AGAINST\s*\(~i', $sql, $against, 0, $close + 1) !== 1) {
                continue;
            }
            $from = $close + 1 + strlen($against[0]);
            $end = self::closing($sql, $from);
            if ($end === null) {
                continue;
            }
            $query = substr($sql, $from, $end - $from);
            $mode = 'NATURAL';
            $modifier = self::topLevel($query, '~\s+(?:IN\s+(?:BOOLEAN|NATURAL\s+LANGUAGE)\s+MODE|WITH\s+QUERY\s+EXPANSION)\b~i');
            if ($modifier !== null) {
                $mode = preg_match('~\bBOOLEAN\b~i', substr($query, $modifier)) === 1 ? 'BOOLEAN' : 'NATURAL';
                $query = substr($query, 0, $modifier);
            }
            $replacement = 'fulltext_match(' . $query . ", '" . $mode . "', " . substr($sql, $open, $close - $open) . ')';
            $sql = substr($sql, 0, $start) . $replacement . substr($sql, $end + 1);
            $offset = $start + strlen($replacement);
        }

        return $sql;
    }

    /**
     * SQLite's GROUP_CONCAT takes DISTINCT or a separator, not both: use our own aggregate.
     * It can only sort by the value itself, which is what DISTINCT allows in MySQL anyway.
     *
     * @param list<string> $literals
     */
    private static function groupConcatDistinct(string $arguments, array $literals): ?string
    {
        // Two copies of one expression number their literals differently: compare what they say.
        $text = static fn (string $sql): string => (string) preg_replace_callback(
            '~' . self::LITERAL . '~',
            static fn (array $m): string => SqlScanner::quote($literals[(int) substr($m[0], 1, -1)]),
            trim($sql),
        );

        $pattern = '~^\s*DISTINCT\s+(.+?)(?:\s+ORDER\s+BY\s+(.+?)(?:\s+(ASC|DESC))?)?(?:\s+SEPARATOR\s+(\x00\d+\x00))?\s*$~is';
        if (preg_match($pattern, $arguments, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        [, $value, $sort, $direction, $separator] = $m + [null, null, null, null, null];
        $joined = self::joinValues((string) $value);
        if ($sort !== null && $text($sort) !== $text($value)) {
            return null;
        }
        if ($sort === null && $separator === null && $joined === $value) {
            // SQLite does this one itself.
            return null;
        }
        $order = $sort === null ? '' : ", '" . strtoupper($direction ?? 'ASC') . "'";

        return 'group_concat_distinct(' . $joined . ', ' . ($separator ?? "','") . $order . ')';
    }

    /**
     * Replace every call of a function whose arguments the callback can rewrite.
     *
     * @param callable(string): ?string $replace Receives the text between the parentheses.
     */
    private static function eachCall(string $sql, string $name, callable $replace): string
    {
        $offset = 0;
        while (preg_match('~\b' . $name . '\s*\(~i', $sql, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1];
            $open = $start + strlen($match[0][0]);
            $close = self::closing($sql, $open);
            $offset = $open;
            if ($close === null) {
                break;
            }
            $replacement = $replace(substr($sql, $open, $close - $open));
            if ($replacement !== null) {
                $sql = substr($sql, 0, $start) . $replacement . substr($sql, $close + 1);
                $offset = $start + strlen($replacement);
            }
        }

        return $sql;
    }

    /** The offset of the parenthesis that closes the one opened just before $from. */
    private static function closing(string $sql, int $from): ?int
    {
        $depth = 1;
        for ($i = $from, $length = strlen($sql); $i < $length; ++$i) {
            if ($sql[$i] === '(') {
                ++$depth;
            } elseif ($sql[$i] === ')' && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }

    /** The offset of the first match that is not inside parentheses. */
    private static function topLevel(string $text, string $pattern, ?int &$length = null): ?int
    {
        $offset = 0;
        while (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$found, $at] = $match[0];
            $before = substr($text, 0, $at);
            if (substr_count($before, '(') === substr_count($before, ')')) {
                $length = strlen($found);

                return $at;
            }
            $offset = $at + 1;
        }

        return null;
    }
}
