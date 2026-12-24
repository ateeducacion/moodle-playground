<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Decides whether a MySQL statement means the same thing to SQLite as it is.
 *
 * The answer is conservative: a statement is only sent straight to SQLite when
 * everything in it is known to be read the same way by both, and by the
 * translator. Anything unknown goes to the translator. A wrong "no" costs
 * time; a wrong "yes" would return different data.
 */
final class PassthroughPolicy
{
    public const SELECT = 'SELECT';
    public const INSERT = 'INSERT';
    public const UPDATE = 'UPDATE';
    public const DELETE = 'DELETE';

    /**
     * Constructs that SQLite rejects, reads differently from MySQL, or that the
     * translator rewrites. Matched against the skeleton, so never against data.
     */
    private const RISKY = '~
          \|\| | && | <=> | := | @ | \^ | \{
        | ; \s* \S
        | \b (?: XOR | DIV | MOD | REGEXP | RLIKE | BINARY | CAST | CONVERT | INTERVAL | DUAL
               | IGNORE | DUPLICATE | STRAIGHT_JOIN | PARTITION ) \b
        | \b SQL_[A-Z_]+ \b
        | \b FOR \s+ UPDATE \b
        | \b LOCK \s+ IN \b
        | \b (?: USE | FORCE ) \s+ (?: INDEX | KEY ) \b
        | \b INTO \s+ (?: OUTFILE | DUMPFILE ) \b
        | \b 0x[0-9a-f]+ \b
        | \b 0b[01]+ \b
        | \b [xbn] \?
        | \b _[a-z0-9]+ \s* \?
        | \? \s* \?
        | \b (?: DATE | TIME | TIMESTAMP ) \s* \?
        | \b (?: INFORMATION_SCHEMA | PERFORMANCE_SCHEMA | MYSQL ) \s* \.
        | \b _wp_sqlite_ | \b sqlite_
    ~xi';

    /**
     * Words that may be followed by "(": SQL keywords, and the functions that
     * SQLite implements natively with the result the translator would give.
     */
    private const CALLABLE = [
        'ALL' => true, 'AND' => true, 'AS' => true, 'BY' => true, 'DISTINCT' => true, 'ELSE' => true,
        'EXISTS' => true, 'FROM' => true, 'HAVING' => true, 'IN' => true, 'JOIN' => true, 'NOT' => true,
        'ON' => true, 'OR' => true, 'SELECT' => true, 'THEN' => true, 'UNION' => true, 'USING' => true,
        'VALUES' => true, 'WHEN' => true, 'WHERE' => true,
        'ABS' => true, 'AVG' => true, 'COALESCE' => true, 'COUNT' => true, 'IFNULL' => true,
        'LOWER' => true, 'LTRIM' => true, 'MAX' => true, 'MIN' => true, 'MYSQL_COMPARE' => true, 'NULLIF' => true,
        'QUOTE' => true, 'REPLACE' => true, 'RTRIM' => true, 'SUBSTR' => true, 'SUBSTRING' => true,
        'SUM' => true, 'TRIM' => true, 'UPPER' => true,
    ];

    private const IDENTIFIER = '`?([A-Za-z0-9_$]+)`?';

    /**
     * The statement kind when the statement may run on SQLite unchanged, or null.
     */
    public static function directKind(ScannedSql $scan): ?string
    {
        if ($scan->sqlite === null) {
            return null;
        }

        $skeleton = $scan->skeleton;
        $start = strspn($skeleton, " \t\r\n(");
        $kind = strtoupper(substr($skeleton, $start, strcspn($skeleton, " \t\r\n(", $start)));
        if ($kind !== self::SELECT && $kind !== self::INSERT && $kind !== self::UPDATE && $kind !== self::DELETE) {
            return null;
        }
        if ($kind !== self::SELECT && self::writeTarget($kind, $skeleton) === null) {
            return null;
        }
        if (preg_match(self::RISKY, $skeleton) === 1) {
            return null;
        }
        if (!self::callsAreKnown($kind, $skeleton) || !self::likeIsSafe($scan) || self::hasDateLiteral($scan)) {
            return null;
        }

        return $kind;
    }

    /**
     * The table a simple INSERT, UPDATE or DELETE writes to, and the columns an INSERT lists.
     *
     * @return array{table: string, columns: list<string>}|null Null when the statement is not
     *                                                          a single-table write in its plain form.
     */
    public static function writeTarget(string $kind, string $skeleton): ?array
    {
        $pattern = match ($kind) {
            self::INSERT => '~^\s*INSERT\s+INTO\s+' . self::IDENTIFIER . '\s*\(([^()]*)\)\s*VALUES\s*\(~i',
            self::UPDATE => '~^\s*UPDATE\s+' . self::IDENTIFIER . '\s+SET\s~i',
            self::DELETE => '~^\s*DELETE\s+FROM\s+' . self::IDENTIFIER . '\s*(?:WHERE\s[^;]*)?;?\s*$~i',
            default => null,
        };
        if ($pattern === null || preg_match($pattern, $skeleton, $match) !== 1) {
            return null;
        }
        // UPDATE and DELETE take ORDER BY and LIMIT in MySQL; SQLite is not built with them.
        if ($kind !== self::INSERT && preg_match('~\b(?:ORDER\s+BY|LIMIT)\b~i', $skeleton) === 1) {
            return null;
        }

        $columns = [];
        if ($kind === self::INSERT) {
            foreach (explode(',', $match[2]) as $column) {
                $columns[] = strtolower(trim($column, " \t\r\n`"));
            }
        }

        return ['table' => $match[1], 'columns' => $columns];
    }

    private static function callsAreKnown(string $kind, string $skeleton): bool
    {
        if ($kind === self::INSERT) {
            // "INSERT INTO name (" is a column list, not a call.
            $skeleton = (string) preg_replace('~^\s*INSERT\s+INTO\s+' . self::IDENTIFIER . '~i', '', $skeleton);
        }
        preg_match_all('~([A-Za-z_][A-Za-z0-9_$]*)\s*\(~', $skeleton, $matches);
        $substrings = false;
        foreach ($matches[1] as $name) {
            $name = strtoupper($name);
            if (!isset(self::CALLABLE[$name])) {
                return false;
            }
            $substrings = $substrings || $name === 'SUBSTR' || $name === 'SUBSTRING';
        }

        return !$substrings || self::substringsAreSafe($skeleton);
    }

    /** SQLite reads a position of 0, and negative positions and lengths, in another way. */
    private static function substringsAreSafe(string $skeleton): bool
    {
        preg_match_all('~\bSUBSTR(?:ING)?\s*(?=(\((?:[^()]++|(?1))*+\)))~i', $skeleton, $calls);
        foreach ($calls[1] as $call) {
            $arguments = array_map('trim', explode(',', (string) preg_replace('~(\((?:[^()]++|(?1))*+\))~', '', substr($call, 1, -1))));
            if (preg_match('~^[1-9]\d*$~D', $arguments[1] ?? '') !== 1 || preg_match('~^\d+$~D', $arguments[2] ?? '0') !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * MySQL escapes LIKE wildcards with a backslash by default; SQLite has no default.
     */
    private static function likeIsSafe(ScannedSql $scan): bool
    {
        $likes = preg_match_all('~\bLIKE\b~i', $scan->skeleton);
        if ($likes === 0) {
            return true;
        }
        if ($likes === preg_match_all('~\bESCAPE\b~i', $scan->skeleton)) {
            return true;
        }

        return !$scan->hasBackslash && $likes === preg_match_all('~\bLIKE\s*\?~i', $scan->skeleton);
    }

    private static function hasDateLiteral(ScannedSql $scan): bool
    {
        foreach ($scan->literals as $literal) {
            if (self::changesAsDate($literal)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the translator would change a string because it looks like a date: it adds
     * the zeros that are missing, turns ISO 8601 into MySQL's format, and replaces a
     * datetime that does not exist with zeros.
     */
    public static function changesAsDate(string $literal): bool
    {
        // No "D" modifier: the translator's own test accepts a final line break too.
        if (preg_match('~^\d{4}-\d{1,2}-\d{1,2}(?:([ T])\d{1,2}:\d{1,2}:\d{1,2}(Z)?)?$~', $literal, $match) !== 1) {
            return false;
        }
        [$separator, $zone] = [$match[1] ?? '', $match[2] ?? ''];
        if (($separator === 'T' && $zone === 'Z') || preg_match('~^\d{4}-\d\d-\d\d(?:[ T]\d\d:\d\d:\d\dZ?)?$~D', $literal) !== 1) {
            return true;
        }

        return $separator === ' ' && $zone === '' && $literal !== '0000-00-00 00:00:00' && strtotime($literal) === false;
    }
}
