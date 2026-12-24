<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Rewriter;
use MysqlShim\Schema;
use MysqlShim\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rewrites that depend on the type of a column. RewriterTest has the ones that do
 * not, and MysqlReferenceTest checks that all of them give the right rows.
 */
final class ExpressionsTest extends TestCase
{
    /** Name, MySQL type, scale and extra attributes of the columns of the tables. */
    private const TABLES = [
        'a' => [
            ['id', 'int', 0, 'auto_increment'], ['n', 'bigint', 0, ''], ['x', 'varchar', null, ''], ['lt', 'longtext', null, ''],
            ['d', 'decimal', 3, ''], ['r', 'double', null, ''], ['made', 'datetime', null, ''], ['day', 'date', null, ''],
        ],
        'b' => [['id', 'int', 0, ''], ['a_id', 'int', 0, ''], ['x', 'int', 0, ''], ['name', 'varchar', null, '']],
    ];

    private static function schema(): Schema
    {
        $pdo = mysql_shim_test_pdo();
        $storage = ['int' => 'INTEGER', 'bigint' => 'INTEGER', 'decimal' => 'REAL', 'double' => 'REAL'];
        foreach (self::TABLES as $table => $columns) {
            $definition = array_map(static fn (array $column): string => $column[0] . ' ' . ($storage[$column[1]] ?? 'TEXT'), $columns);
            $pdo->exec('CREATE TABLE ' . $table . ' (' . implode(', ', $definition) . ')');
        }

        return new Schema($pdo, static fn (string $table): array => self::TABLES[$table] ?? []);
    }

    private static function rewrite(string $sql, bool $roundIntegers = false): string
    {
        return Rewriter::rewrite($sql, SqlScanner::scan($sql), self::schema(), $roundIntegers);
    }

    /** @return iterable<string, array{string, string}> */
    public static function typedProvider(): iterable
    {
        // A text column and a number.
        yield 'range of a text column' => ['SELECT 1 FROM a WHERE x > 18', 'SELECT 1 FROM a WHERE x + 0 > 18'];
        yield 'range of a text column, number first' => ['SELECT 1 FROM a WHERE 18 <= `a`.`x`', 'SELECT 1 FROM a WHERE 18 <= `a`.`x` + 0'];
        yield 'range of a numeric column' => ['SELECT 1 FROM a WHERE n > 18 AND d < 1.5', 'SELECT 1 FROM a WHERE n > 18 AND d < 1.5'];
        yield 'equality with a text column keeps the index' => ['SELECT 1 FROM a WHERE x = 18 AND x > 1', 'SELECT 1 FROM a WHERE x = 18 AND x + 0 > 1'];
        yield 'equality of a text column with a computed number' => ['SELECT 1 FROM a WHERE x = n / 2', 'SELECT 1 FROM a WHERE x + 0 = n * 1.0 / 2'];
        yield 'text column between numbers' => ['SELECT 1 FROM a WHERE x BETWEEN 4 AND 30', 'SELECT 1 FROM a WHERE x + 0 BETWEEN 4 AND 30'];
        yield 'text column between a string and a number' => ["SELECT 1 FROM a WHERE x NOT BETWEEN '4' AND 30", 'SELECT 1 FROM a WHERE x + 0 NOT BETWEEN 4 AND 30'];
        yield 'text column between strings' => ["SELECT 1 FROM a WHERE x BETWEEN '4' AND '30' AND n + 1 > 2", "SELECT 1 FROM a WHERE x BETWEEN '4' AND '30' AND n + 1 > 2"];
        yield 'the table decides' => ['SELECT 1 FROM a JOIN b ON b.a_id = a.id WHERE a.x > 1 AND b.x > 1', 'SELECT 1 FROM a JOIN b ON b.a_id = a.id WHERE a.x + 0 > 1 AND b.x > 1'];
        yield 'the alias of the table' => ['SELECT 1 FROM b AS a, a AS b WHERE a.x > 1 AND b.x > 1', 'SELECT 1 FROM b AS a, a AS b WHERE a.x > 1 AND b.x + 0 > 1'];
        yield 'a name in several tables' => ['SELECT 1 FROM a, b WHERE x > 1 AND name > 2 AND n > 3', 'SELECT 1 FROM a, b WHERE x + 0 > 1 AND name + 0 > 2 AND n > 3'];
        yield 'a column nobody knows' => ['SELECT 1 FROM a WHERE nope > 1 AND c.x > 1', 'SELECT 1 FROM a WHERE nope > 1 AND c.x > 1'];
        yield 'before the table is known' => ['SELECT x > 18 FROM a', 'SELECT x + 0 > 18 FROM a'];
        yield 'another name for the column' => ['SELECT x AS k, n AS m FROM a HAVING k > 18 AND m > 18', 'SELECT x AS k, n AS m FROM a HAVING k + 0 > 18 AND m > 18'];
        yield 'the name of another column' => ['SELECT n AS x FROM a HAVING x > 18', 'SELECT n AS x FROM a HAVING x > 18'];
        yield 'a column of a subquery' => ['SELECT 1 FROM (SELECT x AS k, n AS m FROM a) q WHERE q.k > 18 AND q.m > 18', 'SELECT 1 FROM (SELECT x AS k, n AS m FROM a) q WHERE q.k + 0 > 18 AND q.m > 18'];
        yield 'one name for two columns' => ['SELECT 1 FROM (SELECT x AS k FROM a) p, (SELECT n AS k FROM a) q WHERE q.k > 18', 'SELECT 1 FROM (SELECT x AS k FROM a) p, (SELECT n AS k FROM a) q WHERE q.k > 18'];

        // The type of an expression comes from its columns.
        yield 'coalesce of numbers' => ["SELECT 1 FROM a WHERE COALESCE(n, 0) > '5'", 'SELECT 1 FROM a WHERE COALESCE(n, 0) > 5'];
        yield 'coalesce of strings' => ["SELECT 1 FROM a WHERE COALESCE(x, '') > '5'", "SELECT 1 FROM a WHERE COALESCE(x, '') > '5'"];
        yield 'coalesce of both' => ["SELECT 1 FROM a WHERE COALESCE(n, 'none') > '5'", "SELECT 1 FROM a WHERE CAST(COALESCE(n, 'none') AS CHAR) > '5'"];
        yield 'coalesce of both, string first' => ["SELECT 1 FROM a WHERE '5' <= IFNULL(n, x)", "SELECT 1 FROM a WHERE '5' <= CAST(IFNULL(n, x) AS CHAR)"];
        yield 'coalesce of both, equality' => ["SELECT 1 FROM a WHERE IFNULL(n, x) = '5'", "SELECT 1 FROM a WHERE IFNULL(n, x) IN ('5', 5)"];
        yield 'coalesce of both, in a list' => ["SELECT 1 FROM a WHERE IFNULL(n, x) IN ('5', 6)", "SELECT 1 FROM a WHERE IFNULL(n, x) IN ('5', 5, 6, '6')"];
        yield 'coalesce of both, in a range' => ["SELECT 1 FROM a WHERE IFNULL(n, x) BETWEEN '5' AND '7'", "SELECT 1 FROM a WHERE CAST(IFNULL(n, x) AS CHAR) BETWEEN '5' AND '7'"];
        yield 'coalesce of both, in a range of numbers' => ['SELECT 1 FROM a WHERE IFNULL(n, x) BETWEEN 5 AND 7', 'SELECT 1 FROM a WHERE IFNULL(n, x) + 0 BETWEEN 5 AND 7'];
        yield 'coalesce of both with a text column' => ['SELECT 1 FROM a WHERE IFNULL(n, x) = lt', 'SELECT 1 FROM a WHERE CAST(IFNULL(n, x) AS CHAR) = lt'];
        yield 'a text column with a coalesce of both' => ['SELECT 1 FROM a WHERE lt = IFNULL(n, x)', 'SELECT 1 FROM a WHERE lt = CAST(IFNULL(n, x) AS CHAR)'];
        yield 'coalesce of coalesces' => ["SELECT 1 FROM a WHERE IFNULL(IFNULL(n, x), 'z') > '5'", "SELECT 1 FROM a WHERE CAST(IFNULL(IFNULL(n, x), 'z') AS CHAR) > '5'"];
        yield 'if skips its condition' => ["SELECT 1 FROM a WHERE IF(x, n, 0) > '5'", 'SELECT 1 FROM a WHERE IF(x, n, 0) > 5'];
        yield 'if with a null' => ["SELECT 1 FROM a WHERE IF(x, n, NULL) > '5'", 'SELECT 1 FROM a WHERE IF(x, n, NULL) > 5'];
        yield 'case' => ["SELECT 1 FROM a WHERE CASE WHEN x THEN n ELSE r END > '5'", 'SELECT 1 FROM a WHERE CASE WHEN x THEN n ELSE r END > 5'];
        yield 'case of nobody knows what' => ["SELECT 1 FROM a WHERE CASE WHEN x THEN nope ELSE r END > '5'", "SELECT 1 FROM a WHERE mysql_compare(quote(CASE WHEN x THEN nope ELSE r END), '5') > 0"];
        yield 'max of a text column' => ["SELECT 1 FROM a HAVING MAX(x) > '5' AND MAX(n) > '5' AND MAX(x) > 5", "SELECT 1 FROM a HAVING MAX(x) > '5' AND MAX(n) > 5 AND MAX(x) + 0 > 5"];
        yield 'subquery' => ["SELECT 1 FROM b WHERE (SELECT n FROM a WHERE a.id = b.id) > '5'", 'SELECT 1 FROM b WHERE (SELECT n FROM a WHERE a.id = b.id) > 5'];
        yield 'name of an expression used before it is known' => [
            "SELECT q.k > '5' FROM (SELECT COALESCE(n, 0) AS k FROM a) q",
            'SELECT q.k > 5 FROM (SELECT COALESCE(n, 0) AS k FROM a) q',
        ];

        // NULLIF compares, but a function does not convert.
        yield 'nullif of a text column and a number' => ['SELECT NULLIF(x, 0) FROM a', 'SELECT CASE WHEN x = 0 THEN NULL ELSE x END FROM a'];
        yield 'nullif of a number and a string' => ["SELECT NULLIF(n, '0') FROM a", "SELECT CASE WHEN n = '0' THEN NULL ELSE n END FROM a"];
        yield 'nullif of an expression and a string' => ["SELECT NULLIF(n + 1, '0') FROM a", 'SELECT CASE WHEN n + 1 = 0 THEN NULL ELSE n + 1 END FROM a'];
        yield 'nullif of the same type' => ["SELECT NULLIF(n, 0), NULLIF(x, '') FROM a", "SELECT NULLIF(n, 0), NULLIF(x, '') FROM a"];

        // Strings that look like a date and are not one for their column.
        yield 'date in a text column' => ["SELECT 1 FROM a WHERE x = '2024-1-5'", "SELECT 1 FROM a WHERE x = CONCAT('2024', '-1-5')"];
        yield 'date in a text column, date first' => ["SELECT 1 FROM a WHERE '2024-1-5' <> a.x", "SELECT 1 FROM a WHERE CONCAT('2024', '-1-5') <> a.x"];
        yield 'date in a list' => ["SELECT 1 FROM a WHERE x IN ('x', '2024-1-5')", "SELECT 1 FROM a WHERE x IN ('x', CONCAT('2024', '-1-5'))"];
        yield 'date in a range' => ["SELECT 1 FROM a WHERE x BETWEEN '2024-1-5' AND '2024-1-6'", "SELECT 1 FROM a WHERE x BETWEEN CONCAT('2024', '-1-5') AND CONCAT('2024', '-1-6')"];
        yield 'date in a date column' => ["SELECT 1 FROM a WHERE made = '2024-1-5 1:2:3' OR day = '2024-1-5'", "SELECT 1 FROM a WHERE made = '2024-1-5 1:2:3' OR day = '2024-1-5'"];
        yield 'date in a column nobody knows' => ["SELECT 1 FROM a WHERE nope = '2024-1-5'", "SELECT 1 FROM a WHERE nope = '2024-1-5'"];
        yield 'date in the select list' => ["SELECT x = '2024-1-5' FROM a", "SELECT x = CONCAT('2024', '-1-5') FROM a"];

        // What is stored.
        yield 'stored date in a text column' => [
            "INSERT INTO a (x, lt, day, made) VALUES ('2024-1-5', '2024-01-01T10:00:00Z', '2024-1-5', '2024-1-5 1:2:3')",
            "INSERT INTO a (x, lt, day, made) VALUES (CONCAT('2024', '-1-5'), CONCAT('2024', '-01-01T10:00:00Z'), '2024-1-5', '2024-1-5 1:2:3')",
        ];
        yield 'stored date in an update' => ["UPDATE a SET x = '2024-1-5', day = '2024-1-5'", "UPDATE a SET x = CONCAT('2024', '-1-5'), day = '2024-1-5'"];
        yield 'stored date in an update of two tables' => ["UPDATE a JOIN b ON b.a_id = a.id SET a.x = '2024-1-5', a.day = '2024-1-5'", "UPDATE a JOIN b ON b.a_id = a.id SET a.x = CONCAT('2024', '-1-5'), a.day = '2024-1-5'"];
        yield 'decimals that fit' => ["INSERT INTO a (d) VALUES (1.5), ('2.125'), (3)", "INSERT INTO a (d) VALUES (1.5), ('2.125'), (3)"];
        yield 'decimals that do not fit' => ["INSERT INTO a (d) VALUES (1.23456), ('-2.0005'), (NULL), (DEFAULT)", "INSERT INTO a (d) VALUES (1.235), ('-2.001'), (NULL), (DEFAULT)"];
        yield 'expression in a decimal column' => ['UPDATE a SET d = d * 1.1, r = r * 1.1', 'UPDATE a SET d = ROUND(d * 1.1, 3), r = r * 1.1'];
        yield 'column in a decimal column' => ["UPDATE a SET d = r, x = '1.23456'", "UPDATE a SET d = ROUND(r, 3), x = '1.23456'"];
        yield 'text in a decimal column' => ["UPDATE a SET d = 'x', n = 1.5", "UPDATE a SET d = 'x', n = 2"];
        yield 'decimals in an integer column' => ["INSERT INTO a (n, x) VALUES ('1.7', '1.7'), (-2.5, 2.5)", "INSERT INTO a (n, x) VALUES ('2', '1.7'), (-3, 2.5)"];
        yield 'without a list of columns' => ["INSERT INTO b VALUES (1, 2.5, 3, '2024-1-5')", "INSERT INTO b VALUES (1, 3, 3, CONCAT('2024', '-1-5'))"];
        yield 'replace' => ['REPLACE INTO a (n) VALUES (1.5)', 'REPLACE INTO a (n) VALUES (2)'];
        yield 'insert from a query' => ['INSERT INTO a (id, d) SELECT id, r FROM a', 'INSERT INTO a (id, d) SELECT id, ROUND(r, 3) FROM a'];
        yield 'insert from a query with a subquery' => [
            'INSERT INTO a (d) SELECT r FROM a WHERE id IN (SELECT a_id FROM b)',
            'INSERT INTO a (d) SELECT ROUND(r, 3) FROM a WHERE id IN (SELECT a_id FROM b)',
        ];
        yield 'on duplicate key' => [
            "INSERT INTO a (id, d) VALUES (1, 2) ON DUPLICATE KEY UPDATE d = d + 0.0001, x = '2024-1-5'",
            "INSERT INTO a (id, d) VALUES (1, 2) ON DUPLICATE KEY UPDATE d = ROUND(d + 0.0001, 3), x = CONCAT('2024', '-1-5')",
        ];
        yield 'a table nobody knows' => ["INSERT INTO nope (d) VALUES (1.23456), ('2024-1-5')", "INSERT INTO nope (d) VALUES (1.23456), ('2024-1-5')"];
        yield 'a condition is not an assignment' => ['UPDATE a SET n = 1 WHERE d = 1.23456', 'UPDATE a SET n = 1 WHERE d = 1.23456'];
    }

    #[DataProvider('typedProvider')]
    public function testUsesTheTypesOfTheColumns(string $sql, string $expected): void
    {
        self::assertSame($expected, self::rewrite($sql));
    }

    public function testRoundsExpressionsInIntegerColumnsOnlyWhenAsked(): void
    {
        $sql = "UPDATE a SET n = n * 1.3, x = n * 1.3, d = 1, id = '5' WHERE n * 1.3 > 2";

        self::assertSame($sql, self::rewrite($sql));
        self::assertSame("UPDATE a SET n = ROUND(n * 1.3, 0), x = n * 1.3, d = 1, id = '5' WHERE n * 1.3 > 2", self::rewrite($sql, true));
        // Without anything else to rewrite.
        self::assertSame('UPDATE a SET n = ROUND(r, 0)', self::rewrite('UPDATE a SET n = r', true));
        self::assertSame('UPDATE a SET n = r /*!40000 */', self::rewrite('UPDATE a SET n = r /*!40000 */', true));
    }

    /** @return iterable<string, array{string}> */
    public static function statementProvider(): iterable
    {
        foreach (['rewritten' => RewriterTest::rewriteProvider(), 'untouched' => RewriterTest::untouchedProvider(), 'typed' => self::typedProvider()] as $group => $statements) {
            foreach ($statements as $name => [$sql]) {
                yield $group . ': ' . $name => [$sql];
            }
        }
        $cases = require __DIR__ . '/reference/cases.php';
        foreach ([...$cases['queries'], ...array_column($cases['writes'], 0)] as $sql) {
            yield $sql => [$sql];
        }
    }

    /** The quick test may only say no to a statement that would come out as it went in. */
    #[DataProvider('statementProvider')]
    public function testTheQuickTestMissesNothing(string $sql): void
    {
        $scan = SqlScanner::scan($sql);
        if (Rewriter::hasExpressions($scan) || !$scan->terminated || str_contains($scan->skeleton, "\0") || preg_match('~^\s*(?:CREATE|SET)\b~i', $sql) === 1) {
            $this->expectNotToPerformAssertions();

            return;
        }

        $parts = explode('?', $scan->skeleton);
        $numbered = array_shift($parts);
        foreach ($parts as $i => $part) {
            $numbered .= "\0" . $i . "\0" . $part;
        }
        $literals = $scan->literals;
        self::assertSame($numbered, \MysqlShim\Expressions::rewrite($numbered, $literals, self::schema()));
    }
}
