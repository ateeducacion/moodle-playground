<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * The SQLite expression for the MySQL functions that the translator lacks or gets wrong.
 *
 * The translator asks here first (see bin/patch-translator.php), with the arguments
 * already translated. Where SQLite can do the work, no PHP function is involved. The
 * arguments of the PHP functions go as text: before PHP 8.4, PDO passes integers to a
 * function in 32 bits, and takes them back the same way.
 */
final class Calls
{
    /** Functions that read one part of a date, and the strftime() format of that part. */
    private const DATE_PARTS = [
        'YEAR' => '%Y', 'MONTH' => '%m', 'DAY' => '%d', 'DAYOFMONTH' => '%d', 'DAYOFYEAR' => '%j',
        'HOUR' => '%H', 'MINUTE' => '%M', 'SECOND' => '%S',
    ];

    /** The DATE_FORMAT() specifiers that strftime() has too. */
    private const FORMATS = [
        '%Y' => '%Y', '%m' => '%m', '%d' => '%d', '%H' => '%H', '%i' => '%M', '%s' => '%S', '%S' => '%S',
        '%T' => '%H:%M:%S', '%j' => '%j', '%w' => '%w', '%%' => '%%',
    ];

    /** Functions of ours that take text and return text, and their number of arguments. */
    private const TEXT = [
        'MD5' => [1, 1], 'SHA' => [1, 1], 'SHA1' => [1, 1], 'SHA2' => [2, 2], 'SUBSTRING_INDEX' => [3, 3],
        'LPAD' => [3, 3], 'RPAD' => [3, 3], 'RIGHT' => [2, 2], 'REPEAT' => [2, 2], 'REVERSE' => [1, 1],
        'STR_TO_DATE' => [2, 2], 'SOUNDEX' => [1, 1], 'FORMAT' => [2, 2], 'JSON_UNQUOTE' => [1, 1], 'TIMEDIFF' => [2, 2],
    ];

    /** The same, for the ones that return a number. */
    private const NUMBER = [
        'CRC32' => [1, 1], 'FIND_IN_SET' => [2, 2], 'LOCATE' => [2, 3], 'WEEK' => [1, 2],
    ];

    /**
     * @param list<string|null> $arguments In SQLite's syntax.
     *
     * @return string|null Null when the translator should go on as usual.
     */
    public static function sql(string $name, array $arguments): ?string
    {
        $count = count($arguments);
        if (in_array(null, $arguments, true)) {
            return null;
        }
        if (isset(self::DATE_PARTS[$name]) && $count === 1) {
            return self::datePart(self::DATE_PARTS[$name], $arguments[0]);
        }
        if (isset(self::TEXT[$name]) && $count >= self::TEXT[$name][0] && $count <= self::TEXT[$name][1]) {
            return self::php($name, $arguments);
        }
        if (isset(self::NUMBER[$name]) && $count >= self::NUMBER[$name][0] && $count <= self::NUMBER[$name][1]) {
            return 'CAST(' . self::php($name, $arguments) . ' AS INTEGER)';
        }

        return match (true) {
            $name === 'GREATEST' && $count > 1 => self::extreme('MAX', $arguments),
            $name === 'LEAST' && $count > 1 => self::extreme('MIN', $arguments),
            $name === 'FIELD' && $count > 1 => self::field($arguments),
            $name === 'ELT' && $count > 1 => self::elt($arguments),
            $name === 'STRCMP' && $count === 2 => self::strcmp($arguments[0], $arguments[1]),
            $name === 'TRUNCATE' && $count === 2, $name === 'ROUND' && $count > 0 && $count < 3 => 'CAST(' . self::php($name, $arguments) . ' AS NUMERIC)',
            // The integer division of MySQL: see Expressions.
            $name === 'MYSQL_DIV' && $count === 2 => 'CAST(' . $arguments[0] . ' / ' . $arguments[1] . ' AS INTEGER)',
            $name === 'FROM_UNIXTIME' && $count === 1 => 'DATETIME(' . $arguments[0] . " + 0, 'unixepoch')",
            $name === 'FROM_UNIXTIME' && $count === 2 => self::dateFormat('DATETIME(' . $arguments[0] . " + 0, 'unixepoch')", $arguments[1]),
            $name === 'UNIX_TIMESTAMP' && $count < 2 => self::datePart('%s', $arguments[0] ?? "'now'"),
            $name === 'DATEDIFF' && $count === 2 => 'CAST(JULIANDAY(DATE(' . $arguments[0] . ')) - JULIANDAY(DATE(' . $arguments[1] . ')) AS INTEGER)',
            $name === 'TIMESTAMPDIFF' && $count === 3 => self::timestampDiff($arguments),
            $name === 'LAST_DAY' && $count === 1 => 'DATE(' . $arguments[0] . ", 'start of month', '+1 month', '-1 day')",
            $name === 'DATE_FORMAT' && $count === 2 => self::dateFormat($arguments[0], $arguments[1]),
            $name === 'WEEKOFYEAR' && $count === 1 => self::sql('WEEK', [$arguments[0], '3']),
            $name === 'QUARTER' && $count === 1 => '((' . self::datePart('%m', $arguments[0]) . ' + 2) / 3)',
            $name === 'DAYOFWEEK' && $count === 1 => '(' . self::datePart('%w', $arguments[0]) . ' + 1)',
            $name === 'WEEKDAY' && $count === 1 => '((' . self::datePart('%w', $arguments[0]) . ' + 6) % 7)',
            // INSTR() in SQLite tells upper from lower case.
            $name === 'INSTR' && $count === 2 => self::sql('LOCATE', [$arguments[1], $arguments[0]]),
            $name === 'SUBSTRING' && $count > 1 => self::substring($arguments),
            // The value as JSON: a string has its quotes, and true is not 1. Expressions asks for the other form.
            $name === 'JSON_EXTRACT' && $count === 2 => '(' . $arguments[0] . ' -> ' . $arguments[1] . ')',
            $name === 'MYSQL_JSON_VALUE' && $count === 2 => 'JSON_EXTRACT(' . $arguments[0] . ', ' . $arguments[1] . ')',
            $name === 'HEX' && $count === 1 => self::hex($arguments[0]),
            // The base goes first in both, but the translator swaps them.
            $name === 'LOG' && $count === 2 => 'CASE WHEN ' . $arguments[0] . ' > 0 AND ' . $arguments[0] . ' <> 1 AND ' . $arguments[1] . ' > 0'
                . ' THEN LOG2(' . $arguments[1] . ') / LOG2(' . $arguments[0] . ') END',
            // Any value of the group will do, and that is what SQLite gives for a column on its own.
            $name === 'ANY_VALUE' && $count === 1 => '(' . $arguments[0] . ')',
            $name === 'ISNULL' && $count === 1 => '(' . $arguments[0] . ' IS NULL)',
            ($name === 'LCASE' || $name === 'LOWER') && $count === 1 => 'LOWER(CAST(' . $arguments[0] . ' AS TEXT))',
            ($name === 'UCASE' || $name === 'UPPER') && $count === 1 => 'UPPER(CAST(' . $arguments[0] . ' AS TEXT))',
            // Bytes in MySQL, characters in SQLite.
            $name === 'LENGTH' && $count === 1 => 'LENGTH(CAST(' . $arguments[0] . ' AS BLOB))',
            $name === 'SPACE' && $count === 1 => self::php('REPEAT', ["' '", $arguments[0]]),
            $name === 'UUID' && $count === 0 => 'mysql_uuid()',
            $name === 'LAST_INSERT_ID' && $count === 0 => 'CAST(mysql_last_insert_id() AS INTEGER)',
            default => null,
        };
    }

    /**
     * TRIM(LEADING 'x' FROM y) and its variants. SQLite has only TRIM(y).
     *
     * @param string      $side   LEADING, TRAILING or BOTH.
     * @param string|null $remove What to remove, in SQLite's syntax. Null for spaces.
     */
    public static function trim(string $side, ?string $remove, string $text): string
    {
        return self::php('TRIM', ["'" . strtoupper($side) . "'", $remove ?? "' '", $text]);
    }

    /** @param list<string> $arguments */
    private static function php(string $name, array $arguments): string
    {
        $text = array_map(static fn (string $argument): string => 'CAST(' . $argument . ' AS TEXT)', $arguments);

        return 'mysql_' . strtolower($name) . '(' . implode(', ', $text) . ')';
    }

    private static function datePart(string $format, string $date): string
    {
        return "CAST(STRFTIME('" . $format . "', " . $date . ') AS INTEGER)';
    }

    /**
     * SQLite's MAX() and MIN() of several values. With a string among them, MySQL compares
     * all of them as strings, and takes "A" and "a" as the same.
     *
     * @param list<string> $arguments
     */
    private static function extreme(string $function, array $arguments): string
    {
        // The first collation there is counts, and a column has its own, also in a CAST.
        $collation = array_filter($arguments, self::isColumn(...)) === [] ? ' COLLATE NOCASE' : '';
        if (preg_match('~ COLLATE \S+$~D', $arguments[0], $written) === 1) {
            $collation = $written[0];
            $arguments[0] = substr($arguments[0], 0, -strlen($collation));
        }
        foreach ($arguments as $argument) {
            if ($argument[0] === "'") {
                $arguments = array_map(static fn (string $argument): string => 'CAST(' . $argument . ' AS TEXT)', $arguments);
                break;
            }
        }
        if ($function === 'MIN') {
            // Of two values that are equal, "a" and "A", MySQL gives the first and this function the last.
            $arguments = array_reverse($arguments);
        }
        $arguments[0] .= $collation;

        return $function . '(' . implode(', ', $arguments) . ')';
    }

    /**
     * FIELD(x, a, b) says where in the list x is. A number written as a string is looked up
     * both ways, because x may be of either type.
     *
     * @param list<string> $arguments
     */
    private static function field(array $arguments): string
    {
        $value = array_shift($arguments);
        $sql = 'CASE ' . $value . (self::isColumn($value) || str_contains($value, ' COLLATE ') ? '' : ' COLLATE NOCASE');
        foreach ($arguments as $i => $argument) {
            $sql .= ' WHEN ' . $argument . ' THEN ' . ($i + 1);
            if (preg_match('~^\'(-?\d+(?:\.\d+)?)\'$~D', $argument, $number) === 1) {
                $sql .= ' WHEN ' . $number[1] . ' THEN ' . ($i + 1);
            } elseif (preg_match('~^-?\d+(?:\.\d+)?$~D', $argument) === 1) {
                $sql .= " WHEN '" . $argument . "' THEN " . ($i + 1);
            }
        }

        return $sql . ' ELSE 0 END';
    }

    /** @param list<string> $arguments */
    private static function elt(array $arguments): string
    {
        $sql = 'CASE CAST(' . array_shift($arguments) . ' AS INTEGER)';
        foreach ($arguments as $i => $argument) {
            $sql .= ' WHEN ' . ($i + 1) . ' THEN ' . $argument;
        }

        return $sql . ' END';
    }

    /** Whether an expression is a plain column, which has a collation. */
    private static function isColumn(string $sql): bool
    {
        return preg_match('~^(?:(?:`(?:[^`]|``)+`|"(?:[^"]|"")+"|[A-Za-z_][\w$]*)(?:\.(?!$)|$))+$~D', $sql) === 1;
    }

    /** @param list<string> $arguments */
    private static function substring(array $arguments): ?string
    {
        // SQLite gives the same for a position from 1 on, and that is what most statements have.
        $isPlain = preg_match('~^[1-9]\d*$~D', $arguments[1]) === 1 && preg_match('~^\d+$~D', $arguments[2] ?? '0') === 1;

        return $isPlain ? 'SUBSTR(' . implode(', ', $arguments) . ')' : self::php('SUBSTRING', $arguments);
    }

    /** HEX() of a number is its hexadecimal form, and of anything else, the one of its bytes. */
    private static function hex(string $value): string
    {
        return 'CASE TYPEOF(' . $value . ") WHEN 'null' THEN NULL WHEN 'integer' THEN PRINTF('%X', " . $value . ")"
            . " WHEN 'real' THEN PRINTF('%X', CAST(ROUND(" . $value . ') AS INTEGER)) ELSE HEX(' . $value . ') END';
    }

    private static function strcmp(string $a, string $b): string
    {
        [$a, $b] = ['CAST(' . $a . ' AS TEXT)' . (str_contains($a, ' COLLATE ') ? '' : ' COLLATE NOCASE'), 'CAST(' . $b . ' AS TEXT)'];

        return '((' . $a . ' > ' . $b . ') - (' . $a . ' < ' . $b . '))';
    }

    /** @param list<string> $arguments */
    private static function timestampDiff(array $arguments): ?string
    {
        // The unit is a word, which the translator took for a column.
        $unit = strtoupper(trim($arguments[0], '`"'));
        if (preg_match('~^(?:SQL_TSI_)?(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|QUARTER|YEAR)$~D', $unit, $match) !== 1) {
            return null;
        }

        return 'CAST(' . self::php('TIMESTAMPDIFF', ["'" . $match[1] . "'", $arguments[1], $arguments[2]]) . ' AS INTEGER)';
    }

    private static function dateFormat(string $date, string $format): string
    {
        if (preg_match('~^\'(?:[^%\']|%[YmdHisSTjw%])*\'$~D', $format) === 1) {
            return 'STRFTIME(' . strtr($format, self::FORMATS) . ', ' . $date . ')';
        }

        return self::php('DATE_FORMAT', [$date, $format]);
    }

    /**
     * Whether the joined tables of an UPDATE cannot be told apart from their conditions: there
     * is an outer join, or a join on the columns that both tables have.
     */
    public static function hasOuterJoin(\WP_Parser_Node $tables): bool
    {
        foreach ($tables->get_child_nodes() as $child) {
            if ($child->rule_name === 'subquery') {
                continue;
            }
            if (in_array($child->rule_name, ['outerJoinType', 'naturalJoinType', 'identifierListWithParentheses'], true) || self::hasOuterJoin($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the query itself, and not one inside it, calls an aggregate function: HAVING
     * is then about the groups, and otherwise about the rows.
     */
    public static function hasAggregate(\WP_Parser_Node $node): bool
    {
        if ($node->rule_name === 'subquery') {
            return false;
        }
        if ($node->rule_name === 'sumExpr' && !$node->has_child_node('windowingClause')) {
            return true;
        }
        if ($node->rule_name === 'functionCall' && stripos((string) $node->get_first_descendant_token()?->get_value(), 'group_concat') === 0) {
            return true;
        }
        foreach ($node->get_child_nodes() as $child) {
            if (self::hasAggregate($child)) {
                return true;
            }
        }

        return false;
    }
}
