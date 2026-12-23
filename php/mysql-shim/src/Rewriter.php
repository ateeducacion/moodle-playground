<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Rewrites the few MySQL constructs that neither SQLite nor the translator
 * accepts into an equivalent that the translator does accept.
 *
 * It works on the skeleton, so it never looks inside string literals, and it
 * returns the statement untouched unless one of the constructs is present.
 */
final class Rewriter
{
    /** How two values are compared. */
    private const COMPARATOR = '(?:=|<>|!=|<=|>=|<|>)';

    /** A cheap test that rules out most statements. */
    private const TRIGGER = '~18446744073709551615|\^|\bSEPARATOR\b|\bGROUP_CONCAT\s*\(\s*DISTINCT\b|\bPOSITION\s*\(|\bCOLLATE\b|\bESCAPE\b|\bAGAINST\b'
        . '|(?:\)|\bEND)\s*' . self::COMPARATOR . '\s*\?'
        . '|[-+*/%]\s*(?:[A-Za-z0-9_$.`]+|\?)\s*' . self::COMPARATOR . '\s*\?'
        . '|\bHAVING\b|(?:\b(?:FROM|JOIN)|,)\s*\(\s*SELECT\b~i';

    /** A comparison with a string literal that ends a condition. */
    private const COMPARISON = '~(?<![<>=!:])(' . self::COMPARATOR . ')\s*\x00(\d+)\x00'
        . '(?=\s*(?:\)|,|;|$|(?:AND|OR|ORDER|GROUP|HAVING|LIMIT|THEN|ELSE|WHEN|END|UNION|FROM|AS|WHERE|JOIN|LEFT|RIGHT|INNER|CROSS|NATURAL)\b))~i';

    /** What may come right before the expression for it to be the whole left side. */
    private const BEFORE_OPERAND = '~(?:^|\(|,|\b(?:AND|OR|WHERE|HAVING|ON|WHEN|NOT|THEN|ELSE|SELECT))\s*$~i';

    /** A name, with or without the table it belongs to. */
    private const NAME = '~^(?:`?([A-Za-z_][A-Za-z0-9_$]*)`?\.)?`?([A-Za-z_][A-Za-z0-9_$]*)`?$~D';

    /** Where a clause starts. */
    private const CLAUSE = '~\b(?:SELECT|FROM|WHERE|HAVING|ON|SET|BY|VALUES|UPDATE|LIMIT)\b~i';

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

    public static function rewrite(string $sql, ScannedSql $scan): string
    {
        $skeleton = $scan->skeleton;
        if (preg_match(self::TRIGGER, $skeleton) !== 1 || !$scan->terminated || str_contains($skeleton, "\0")) {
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
        $rewritten = self::apply($numbered, $literals);
        if ($rewritten === $numbered) {
            return $sql;
        }

        return (string) preg_replace_callback(
            '~' . self::LITERAL . '~',
            static fn (array $m): string => SqlScanner::quote($literals[(int) substr($m[0], 1, -1)]),
            $rewritten,
        );
    }

    /** @param list<string> $literals Changed in place when a pattern is rewritten. */
    private static function apply(string $sql, array &$literals): string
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
            if ($separator === null) {
                return null;
            }
            $order = self::topLevel(substr($arguments, 0, $separator), '~\s+ORDER\s+BY\s~i');
            $value = substr($arguments, 0, $order ?? $separator);
            $ordering = $order === null ? '' : substr($arguments, $order, $separator - $order);

            return 'GROUP_CONCAT(' . $value . ', ' . substr($arguments, $separator + $length) . $ordering . ')';
        });

        $sql = self::compareLikeMysql($sql, $literals);

        // SQLite has no XOR operator.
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
        if ($sort !== null && $text($sort) !== $text($value)) {
            return null;
        }
        if ($sort === null && $separator === null) {
            // SQLite does this one itself.
            return null;
        }
        $order = $sort === null ? '' : ", '" . strtoupper($direction ?? 'ASC') . "'";

        return 'group_concat_distinct(' . $value . ', ' . ($separator ?? "','") . $order . ')';
    }

    /**
     * MySQL turns '5' into a number when the other side of a comparison is a number.
     * SQLite does that for a column, but not for a computed value such as COUNT(*), CASE
     * or a + b: there it ranks every number below every string. Applications that send
     * all their parameters as strings depend on MySQL's rule, so the comparison is made
     * by a function.
     *
     * A column alone is left to SQLite, which can then use its indexes. The exception is
     * a name that stands for a computed value: any name in HAVING, a column of a subquery
     * in FROM, and the alias such a subquery gives to an expression.
     *
     * @param list<string> $literals
     */
    private static function compareLikeMysql(string $sql, array $literals): string
    {
        if (preg_match('~^\s*\(?\s*(?:SELECT|INSERT|UPDATE|DELETE|REPLACE|WITH)\b~i', $sql) !== 1) {
            // Never inside a table definition: the schema must not depend on our function.
            return $sql;
        }
        if (preg_match_all(self::COMPARISON, $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
            return $sql;
        }
        $aliases = null;

        // From the end, so that earlier offsets stay valid.
        foreach (array_reverse($matches) as $m) {
            if (preg_match('~^-?\d+(?:\.\d+)?$~D', $literals[(int) $m[2][0]]) !== 1) {
                continue;
            }
            $end = self::endOfText($sql, $m[0][1]);
            $computed = false;
            $start = self::operandStart($sql, $end, $computed);
            if ($start === null || preg_match(self::BEFORE_OPERAND, substr($sql, 0, $start)) !== 1) {
                continue;
            }
            $operand = substr($sql, $start, $end - $start);
            if (!$computed) {
                $aliases ??= self::aliases($sql);
                if (!self::namesAComputedValue($operand, substr($sql, 0, $start), $aliases)) {
                    continue;
                }
            }
            $tail = $m[0][1] + strlen($m[0][0]);
            $sql = substr($sql, 0, $start)
                . 'mysql_compare(CAST(' . $operand . ' AS CHAR), typeof(' . $operand . '), ' . "\0" . $m[2][0] . "\0" . ') ' . $m[1][0] . ' 0'
                . substr($sql, $tail);
        }

        return $sql;
    }

    /**
     * Where the expression that ends at $end begins: one term, or several joined by arithmetic.
     *
     * @param bool $computed Set when the expression is more than a name, a number or a literal.
     */
    private static function operandStart(string $sql, int $end, bool &$computed): ?int
    {
        $start = self::termStart($sql, $end, $computed);
        if ($start === null) {
            return null;
        }
        while (true) {
            $operator = self::endOfText($sql, $start) - 1;
            if ($operator < 0 || !str_contains('+-*/%', $sql[$operator])) {
                return $start;
            }
            $computed = true;
            $term = self::termStart($sql, self::endOfText($sql, $operator), $computed);
            if ($term === null && $sql[$operator] !== '-' && $sql[$operator] !== '+') {
                return null;
            }
            // Without a term before it, the operator is the sign of this one.
            $start = $term ?? $operator;
        }
    }

    /** Where the text before $end ends, once the white space is left out. A literal's NUL is text. */
    private static function endOfText(string $sql, int $end): int
    {
        return strlen(rtrim(substr($sql, 0, $end), " \t\r\n"));
    }

    /** Where the group, call, CASE, name, number or literal that ends at $end begins. */
    private static function termStart(string $sql, int $end, bool &$computed): ?int
    {
        if ($end === 0) {
            return null;
        }
        if ($sql[$end - 1] === ')') {
            $computed = true;

            return self::groupStart($sql, $end - 1);
        }
        if (preg_match('~(?:\x00\d+\x00|[A-Za-z0-9_$.`]+)$~D', substr($sql, 0, $end), $word, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        [$text, $at] = $word[0];
        if (strcasecmp($text, 'END') === 0) {
            $computed = true;

            return self::caseStart($sql, $at);
        }

        return isset(self::KEYWORDS[strtoupper($text)]) ? null : $at;
    }

    /**
     * The names a statement gives to things that are not columns of a table.
     *
     * @return array{subqueries: array<string, true>, values: array<string, true>} In lower case:
     *         the names of the subqueries in FROM, and the names given to computed values.
     */
    private static function aliases(string $sql): array
    {
        $aliases = ['subqueries' => [], 'values' => []];
        preg_match_all(
            '~(?:(\)|\bEND\b)\s*(?:\bAS\b\s*)?|\bAS\s+)`?([A-Za-z_][A-Za-z0-9_$]*)`?~i',
            $sql,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        );
        foreach ($matches as $m) {
            $name = strtolower($m[2][0]);
            if ($m[1][1] === -1) {
                // "expression AS name": it counts when the expression is computed.
                $computed = false;
                self::operandStart($sql, self::endOfText($sql, $m[0][1]), $computed);
                if ($computed) {
                    $aliases['values'][$name] = true;
                }
                continue;
            }
            $aliases['values'][$name] = true;
            if ($m[1][0] === ')') {
                $open = self::groupStart($sql, $m[1][1]);
                if ($open !== null && preg_match('~\G\(\s*SELECT\b~i', $sql, $select, 0, $open) === 1) {
                    $aliases['subqueries'][$name] = true;
                }
            }
        }

        return $aliases;
    }

    /**
     * Whether a name, in the place where it is compared, can stand for a computed value.
     *
     * @param array{subqueries: array<string, true>, values: array<string, true>} $aliases
     */
    private static function namesAComputedValue(string $operand, string $before, array $aliases): bool
    {
        if (preg_match(self::NAME, $operand, $name) !== 1) {
            return false;
        }
        // The clause the name is in: the last one that starts outside a finished group.
        do {
            $before = (string) preg_replace('~\([^()]*\)~', '', $before, -1, $groups);
        } while ($groups > 0);
        if (preg_match_all(self::CLAUSE, $before, $clauses) === 0) {
            return false;
        }
        $clause = strtoupper((string) end($clauses[0]));
        if ($clause === 'HAVING') {
            return true;
        }
        if ($clause !== 'WHERE' && $clause !== 'ON') {
            // An assignment, or a place where no alias can be used.
            return false;
        }

        return $name[1] !== ''
            ? isset($aliases['subqueries'][strtolower($name[1])])
            : $aliases['subqueries'] !== [] && isset($aliases['values'][strtolower($name[2])]);
    }

    /** Where the group or call that ends with the parenthesis at $close begins. */
    private static function groupStart(string $sql, int $close): ?int
    {
        $depth = 0;
        for ($i = $close; $i >= 0; --$i) {
            if ($sql[$i] === ')') {
                ++$depth;
            } elseif ($sql[$i] === '(' && --$depth === 0) {
                if (preg_match('~([A-Za-z_][A-Za-z0-9_$]*)\s*$~', substr($sql, 0, $i), $name, PREG_OFFSET_CAPTURE) === 1
                    && !isset(self::KEYWORDS[strtoupper($name[1][0])])) {
                    return $name[1][1];
                }

                return $i;
            }
        }

        return null;
    }

    /** Where the CASE that the END at $end closes begins. */
    private static function caseStart(string $sql, int $end): ?int
    {
        preg_match_all('~\b(?:CASE|END)\b~i', substr($sql, 0, $end), $words, PREG_OFFSET_CAPTURE);
        $depth = 1;
        foreach (array_reverse($words[0]) as [$word, $at]) {
            $depth += strcasecmp($word, 'END') === 0 ? 1 : -1;
            if ($depth === 0) {
                return $at;
            }
        }

        return null;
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
