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
        'Mixed' => [['Price', 'decimal', 2, ''], ['Note', 'varchar', null, '']],
        'b' => [['id', 'int', 0, ''], ['a_id', 'int', 0, ''], ['x', 'int', 0, ''], ['name', 'varchar', null, '']],
        'c' => [
            ['t', 'varchar', null, ''], ['bin', 'varchar', null, ''], ['num', 'int', 0, ''],
            ['made', 'datetime', null, ''], ['day', 'date', null, ''], ['stamp', 'timestamp', null, ''],
        ],
    ];

    private static function schema(): Schema
    {
        $pdo = mysql_shim_test_pdo();
        $storage = ['int' => 'INTEGER', 'bigint' => 'INTEGER', 'decimal' => 'REAL', 'double' => 'REAL'];
        foreach (self::TABLES as $table => $columns) {
            $definition = array_map(static fn (array $column): string => '"' . $column[0] . '" ' . ($storage[$column[1]] ?? 'TEXT') . ($column[0] === 'bin' ? ' COLLATE BINARY' : ''), $columns);
            $pdo->exec('CREATE TABLE ' . $table . " (\n" . implode(",\n", $definition) . "\n)");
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
        yield 'before the table is known' => ['SELECT x > 18 FROM a', 'SELECT x + 0 > 18 AS `x > 18` FROM a'];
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
        yield 'coalesce of both, in a list' => ["SELECT 1 FROM a WHERE IFNULL(n, x) IN ('5', 6)", "SELECT 1 FROM a WHERE IFNULL(n, x) COLLATE NOCASE IN ('5', 5, 6, '6')"];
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
            "SELECT q.k > 5 AS `q.k > '5'` FROM (SELECT COALESCE(n, 0) AS k FROM a) q",
        ];

        // NULLIF compares, but a function does not convert.
        yield 'nullif of a text column and a number' => ['SELECT NULLIF(x, 0) FROM a', 'SELECT CASE WHEN x = 0 THEN NULL ELSE x END AS `NULLIF(x, 0)` FROM a'];
        yield 'nullif of a number and a string' => ["SELECT NULLIF(n, '0') FROM a", "SELECT CASE WHEN n = '0' THEN NULL ELSE n END AS `NULLIF(n, '0')` FROM a"];
        yield 'nullif of an expression and a string' => ["SELECT NULLIF(n + 1, '0') FROM a", "SELECT CASE WHEN n + 1 = 0 THEN NULL ELSE n + 1 END AS `NULLIF(n + 1, '0')` FROM a"];
        yield 'nullif of the same type' => ["SELECT NULLIF(n, 0), NULLIF(x, '') FROM a", "SELECT NULLIF(n, 0), NULLIF(x, '') FROM a"];

        // Strings that look like a date and are not one for their column.
        yield 'date in a text column' => ["SELECT 1 FROM a WHERE x = '2024-1-5'", "SELECT 1 FROM a WHERE x = CONCAT('2024', '-1-5')"];
        yield 'date in a text column, date first' => ["SELECT 1 FROM a WHERE '2024-1-5' <> a.x", "SELECT 1 FROM a WHERE CONCAT('2024', '-1-5') <> a.x"];
        yield 'date in a list' => ["SELECT 1 FROM a WHERE x IN ('x', '2024-1-5')", "SELECT 1 FROM a WHERE x IN ('x', CONCAT('2024', '-1-5'))"];
        yield 'date in a range' => ["SELECT 1 FROM a WHERE x BETWEEN '2024-1-5' AND '2024-1-6'", "SELECT 1 FROM a WHERE x BETWEEN CONCAT('2024', '-1-5') AND CONCAT('2024', '-1-6')"];
        yield 'date in a date column' => ["SELECT 1 FROM a WHERE made = '2024-1-5 1:2:3' OR day = '2024-1-5'", "SELECT 1 FROM a WHERE made = '2024-01-05 01:02:03' OR day = '2024-01-05'"];
        yield 'date in a column nobody knows' => ["SELECT 1 FROM a WHERE nope = '2024-1-5'", "SELECT 1 FROM a WHERE nope = '2024-1-5'"];
        yield 'date in the select list' => ["SELECT x = '2024-1-5' FROM a", "SELECT x = CONCAT('2024', '-1-5') AS `x = '2024-1-5'` FROM a"];

        // What is stored.
        yield 'stored date in a text column' => [
            "INSERT INTO a (x, lt, day, made) VALUES ('2024-1-5', '2024-01-01T10:00:00Z', '2024-1-5', '2024-1-5 1:2:3')",
            "INSERT INTO a (x, lt, day, made) VALUES (CONCAT('2024', '-1-5'), CONCAT('2024', '-01-01T10:00:00Z'), '2024-01-05', '2024-01-05 01:02:03')",
        ];
        yield 'stored date in an update' => ["UPDATE a SET x = '2024-1-5', day = '2024-1-5'", "UPDATE a SET x = CONCAT('2024', '-1-5'), day = '2024-01-05'"];
        yield 'stored date in an update of two tables' => ["UPDATE a JOIN b ON b.a_id = a.id SET a.x = '2024-1-5', a.day = '2024-1-5'", "UPDATE a JOIN b ON b.a_id = a.id SET a.x = CONCAT('2024', '-1-5'), a.day = '2024-01-05'"];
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

        // How the parts of a statement are read.
        yield 'order by an alias' => [
            "SELECT COUNT(*) AS c FROM a GROUP BY x ORDER BY c > '1', x > 1",
            'SELECT COUNT(*) AS c FROM a GROUP BY x ORDER BY c > 1, x + 0 > 1',
        ];
        yield 'group by an alias' => [
            "SELECT n + 1 AS c FROM a GROUP BY c > '1' ORDER BY 1",
            'SELECT n + 1 AS c FROM a GROUP BY c > 1 ORDER BY 1',
        ];
        yield 'straight join' => [
            'SELECT 1 FROM b STRAIGHT_JOIN a ON a.id = b.a_id WHERE a.x > 1',
            'SELECT 1 FROM b JOIN a ON a.id = b.a_id WHERE a.x + 0 > 1',
        ];
        yield 'straight join after select' => [
            "SELECT STRAIGHT_JOIN n + 1 > '5' FROM a",
            "SELECT  n + 1 > 5 AS `n + 1 > '5'` FROM a",
        ];
        yield 'left join' => [
            'SELECT 1 FROM b LEFT OUTER JOIN a ON a.id = b.a_id AND a.x > 1 WHERE a.x > 1',
            'SELECT 1 FROM b LEFT OUTER JOIN a ON a.id = b.a_id AND a.x + 0 > 1 WHERE a.x + 0 > 1',
        ];
        yield 'comma after on' => [
            'SELECT 1 FROM b JOIN b c ON c.id = b.id, a WHERE a.x > 1',
            'SELECT 1 FROM b JOIN b c ON c.id = b.id, a WHERE a.x + 0 > 1',
        ];
        yield 'index hint' => [
            'SELECT 1 FROM a use index (idx) WHERE x > 1 AND n > 1',
            'SELECT 1 FROM a use index (idx) WHERE x + 0 > 1 AND n > 1',
        ];
        yield 'index hint after an alias' => [
            'SELECT 1 FROM a t FORCE INDEX (idx) JOIN b ON b.id = t.id WHERE t.x > 1',
            'SELECT 1 FROM a t FORCE INDEX (idx) JOIN b ON b.id = t.id WHERE t.x + 0 > 1',
        ];
        yield 'alias without spaces' => [
            'SELECT 1 FROM a AS`q` WHERE `q`.x > 1',
            'SELECT 1 FROM a AS`q` WHERE `q`.x + 0 > 1',
        ];
        yield 'alias in capitals' => [
            'SELECT 1 FROM a AS Q WHERE q.X > 1 AND Q.n > 1',
            'SELECT 1 FROM a AS Q WHERE q.X + 0 > 1 AND Q.n > 1',
        ];
        yield 'cte in capitals' => [
            "WITH Q AS (SELECT COUNT(*) AS C FROM a) SELECT 1 FROM q AS z WHERE Z.c > '1'",
            'WITH Q AS (SELECT COUNT(*) AS C FROM a) SELECT 1 FROM q AS z WHERE Z.c > 1',
        ];
        yield 'cte with names' => [
            "WITH q (name, c) AS (SELECT x, COUNT(*) FROM a GROUP BY x) SELECT name FROM q WHERE c > '1' AND name > '1' AND q.name > 1",
            "WITH q (name, c) AS (SELECT x, COUNT(*) FROM a GROUP BY x) SELECT name FROM q WHERE c > 1 AND mysql_compare(quote(name), '1') > 0 AND q.name + 0 > 1",
        ];
        yield 'recursive cte' => [
            "WITH RECURSIVE r (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM r WHERE n < '5') SELECT n FROM r WHERE r.n > '3'",
            "WITH RECURSIVE r (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM r WHERE mysql_compare(quote(n), '5') < 0) SELECT n FROM r WHERE mysql_compare(quote(r.n), '3') > 0",
        ];
        yield 'two ctes' => [
            "WITH p AS (SELECT n + 1 AS k FROM a), q AS (SELECT x AS k2 FROM a) SELECT 1 FROM p, q WHERE p.k > '1' AND q.k2 > 1",
            'WITH p AS (SELECT n + 1 AS k FROM a), q AS (SELECT x AS k2 FROM a) SELECT 1 FROM p, q WHERE p.k > 1 AND q.k2 + 0 > 1',
        ];
        yield 'columns in capitals' => [
            "INSERT INTO a (D, X) VALUES (1.23456, '2024-1-5')",
            "INSERT INTO a (D, X) VALUES (1.235, CONCAT('2024', '-1-5'))",
        ];
        yield 'table in capitals' => [
            "INSERT INTO Mixed (Price) VALUES (1) ON DUPLICATE KEY UPDATE Mixed.Price = Mixed.Price * 1.1, NOTE = '2024-1-5'",
            "INSERT INTO Mixed (Price) VALUES (1) ON DUPLICATE KEY UPDATE Mixed.Price = ROUND(Mixed.Price * 1.1, 2), NOTE = CONCAT('2024', '-1-5')",
        ];
        yield 'update in capitals' => [
            "UPDATE Mixed SET MIXED.PRICE = price * 1.1, Note = '2024-1-5'",
            "UPDATE Mixed SET MIXED.PRICE = ROUND(price * 1.1, 2), Note = CONCAT('2024', '-1-5')",
        ];
        yield 'insert without a list in capitals' => [
            "INSERT INTO Mixed VALUES (1.005, '2024-1-5')",
            "INSERT INTO Mixed VALUES (1.01, CONCAT('2024', '-1-5'))",
        ];
        yield 'update without spaces' => [
            "UPDATE a SET d=d*1.1,x='2024-1-5'",
            "UPDATE a SET d=ROUND(d*1.1, 3),x=CONCAT('2024', '-1-5')",
        ];
        yield 'row with spaces' => [
            "INSERT INTO a ( d , x ) VALUES ( 1.23456 , '2024-1-5' ) , ( DEFAULT , DEFAULT )",
            "INSERT INTO a ( d , x ) VALUES ( 1.235 , CONCAT('2024', '-1-5') ) , ( DEFAULT , DEFAULT )",
        ];
        yield 'values of the new row' => [
            'INSERT INTO a (d) VALUES (1) ON DUPLICATE KEY UPDATE d = VALUES(d) * 1.1, x = VALUES(x), n = VALUES(n)',
            'INSERT INTO a (d) VALUES (1) ON DUPLICATE KEY UPDATE d = ROUND(VALUES(d) * 1.1, 3), x = VALUES(x), n = VALUES(n)',
        ];
        yield 'insert set' => [
            "INSERT INTO a SET d = 1.23456, x = '2024-1-5'",
            "INSERT INTO a SET d = 1.235, x = CONCAT('2024', '-1-5')",
        ];
        yield 'as many decimals as the column' => [
            "INSERT INTO a (d) VALUES (1.234), (1.2345), ('1.2'), ('1.2345'), (12.3e1)",
            "INSERT INTO a (d) VALUES (1.234), (1.235), ('1.2'), ('1.235'), (12.3e1)",
        ];
        yield 'null in capitals' => [
            'INSERT INTO a (d, n) VALUES (null, null), (default, default)',
            'INSERT INTO a (d, n) VALUES (null, null), (default, default)',
        ];
        yield 'subquery as a value' => [
            'INSERT INTO a (d) VALUES ((SELECT r FROM a LIMIT 1))',
            'INSERT INTO a (d) VALUES (ROUND((SELECT r FROM a LIMIT 1), 3))',
        ];
        yield 'insert in parentheses' => [
            'INSERT INTO a (d) (SELECT r FROM a WHERE x > 1)',
            'INSERT INTO a (d) SELECT ROUND(r, 3) FROM a WHERE x + 0 > 1',
        ];
        yield 'alias of a number' => [
            "SELECT 5 AS k, 'x' AS l, NULL AS m FROM a HAVING k > '4' AND l > '4' AND m > '4'",
            "SELECT 5 AS k, 'x' AS l, NULL AS m FROM a HAVING k > 4 AND l > '4' AND mysql_compare(quote(m), '4') > 0",
        ];
        yield 'alias as a string' => [
            "SELECT n + 1 'k', x 'l' FROM a HAVING k > '4' AND l > 4",
            "SELECT n + 1 'k', x 'l' FROM a HAVING k > 4 AND l + 0 > 4",
        ];
        yield 'alias without spaces around' => [
            "SELECT n + 1 AS`k` FROM a HAVING `k` > '4'",
            'SELECT n + 1 AS`k` FROM a HAVING `k` > 4',
        ];
        yield 'alias without as' => [
            "SELECT n + 1 k, n m FROM a HAVING k > '4' AND K < '9' AND m > '4'",
            "SELECT n + 1 k, n m FROM a HAVING k > 4 AND K < 9 AND m > '4'",
        ];
        yield 'one name, number first' => [
            'SELECT 1 FROM (SELECT n AS k FROM a) p, (SELECT x AS k FROM a) q WHERE p.k > 18',
            'SELECT 1 FROM (SELECT n AS k FROM a) p, (SELECT x AS k FROM a) q WHERE p.k > 18',
        ];
        yield 'one name, two types' => [
            "SELECT 1 FROM (SELECT n + 1 AS k FROM a) p, (SELECT CONCAT(x) AS k FROM a) q WHERE p.k > '18'",
            "SELECT 1 FROM (SELECT n + 1 AS k FROM a) p, (SELECT CONCAT(x) AS k FROM a) q WHERE mysql_compare(quote(p.k), '18') > 0",
        ];
        yield 'column of a subquery in capitals' => [
            "SELECT 1 FROM (SELECT n + 1 AS k FROM a) Q WHERE Q.K > '18' AND q.k < '20'",
            'SELECT 1 FROM (SELECT n + 1 AS k FROM a) Q WHERE Q.K > 18 AND q.k < 20',
        ];
        yield 'unknown column of a subquery' => [
            "SELECT 1 FROM (SELECT * FROM a) q WHERE q.k > '18' AND q.k > 18",
            "SELECT 1 FROM (SELECT * FROM a) q WHERE mysql_compare(quote(q.k), '18') > 0 AND q.k + 0 > 18",
        ];
        yield 'union without spaces' => [
            '(SELECT 1)UNION ALL(SELECT 2)',
            'SELECT 1 UNION ALL SELECT 2',
        ];
        yield 'union with spaces' => [
            '( SELECT 1 )  UNION  DISTINCT  ( SELECT 2 )',
            ' SELECT 1   UNION  DISTINCT   SELECT 2 ',
        ];
        yield 'union of queries with an end' => [
            '(SELECT id FROM a ORDER BY id LIMIT 1) UNION (SELECT id FROM b LIMIT 1) ORDER BY id',
            'SELECT * FROM (SELECT id FROM a ORDER BY id LIMIT 1) AS _q1 UNION SELECT * FROM (SELECT id FROM b LIMIT 1) AS _q2 ORDER BY id',
        ];
        yield 'union of unions' => [
            '((SELECT 1) UNION (SELECT 2)) UNION ALL (SELECT 3)',
            'SELECT * FROM (SELECT 1 UNION SELECT 2) AS _q1 UNION ALL SELECT 3',
        ];
        yield 'except and intersect' => [
            '(SELECT id FROM a) EXCEPT (SELECT id FROM b) ',
            'SELECT id FROM a EXCEPT SELECT id FROM b ',
        ];
        yield 'intersect' => [
            '(SELECT id FROM a) INTERSECT (SELECT id FROM b)',
            'SELECT id FROM a INTERSECT SELECT id FROM b',
        ];
        yield 'one query in parentheses' => [
            '(SELECT x > 1 FROM a);',
            'SELECT x + 0 > 1 AS `x > 1` FROM a;',
        ];
        yield 'one query with a limit' => [
            '(SELECT id FROM a) LIMIT 1',
            'SELECT id FROM a LIMIT 1',
        ];
        yield 'union in a subquery' => [
            "SELECT 1 FROM ((SELECT 1 AS k) UNION (SELECT 2)) q WHERE q.k > '1'",
            'SELECT 1 FROM (SELECT 1 AS k UNION SELECT 2) q WHERE q.k > 1',
        ];
        yield 'union with values around' => [
            'SELECT id FROM a UNION(SELECT 1)ORDER BY 1',
            'SELECT id FROM a UNION SELECT 1 ORDER BY 1',
        ];
        yield 'or of conditions' => [
            "SELECT 1 FROM a WHERE (n = 1 OR n = 2) = '1' AND (n IS NULL) = '0' AND (NOT n) = '1' AND (x LIKE 'a%') <> '0'",
            "SELECT 1 FROM a WHERE (n = 1 OR n = 2) = 1 AND (n IS NULL) = 0 AND (NOT n) = 1 AND (x LIKE 'a%') <> 0",
        ];
        yield 'one value in parentheses' => [
            "SELECT 1 FROM a WHERE (n + 1) = '5' AND ((x)) > 5 AND ('5') < n + 1",
            'SELECT 1 FROM a WHERE (n + 1) = 5 AND ((x)) + 0 > 5 AND 5 < n + 1',
        ];
        yield 'pipes without spaces' => [
            'SELECT 1 FROM a WHERE n||id AND n&&id',
            'SELECT 1 FROM a WHERE n OR id AND n AND id',
        ];
        yield 'pipes with spaces' => [
            'SELECT 1 FROM a WHERE n || id && n',
            'SELECT 1 FROM a WHERE n OR id AND n',
        ];
        yield 'interval' => [
            "SELECT 1 FROM a WHERE (made + INTERVAL 1 DAY) > '5' AND (made - INTERVAL n + 1 HOUR) < '5' AND x > 5",
            "SELECT 1 FROM a WHERE (made + INTERVAL 1 DAY) > '5' AND (made - INTERVAL n + 1 HOUR) < '5' AND x + 0 > 5",
        ];
        yield 'interval before more' => [
            "SELECT NOW() - INTERVAL 1 DAY, x > 5, (NOW() + INTERVAL '1' MONTH) > '5' FROM a",
            "SELECT NOW() - INTERVAL 1 DAY, x + 0 > 5 AS `x > 5`, (NOW() + INTERVAL '1' MONTH) > '5' FROM a",
        ];
        yield 'distinct aggregates' => [
            "SELECT 1 FROM a HAVING MAX(DISTINCT x) > '5' AND MAX(DISTINCT n) > '5' AND COUNT(DISTINCT x, n) > '5'",
            "SELECT 1 FROM a HAVING MAX(DISTINCT x) > '5' AND MAX(DISTINCT n) > 5 AND COUNT(DISTINCT CASE WHEN x IS NOT NULL AND n IS NOT NULL THEN CONCAT(quote(x), ',', quote(n)) END COLLATE NOCASE) > 5",
        ];
        yield 'list without spaces' => [
            "SELECT 1 FROM a WHERE n + 1 IN('5') AND n + 1 IN  ('5' , 6 , '7' )",
            'SELECT 1 FROM a WHERE n + 1 IN(5) AND n + 1 IN  (5 , 6 , 7 )',
        ];
        yield 'list of unknown' => [
            "SELECT 1 FROM a WHERE SUBSTRING(x, 1) IN ('5', 6, 'a', 1.5, -2) AND nope(x) NOT IN ('5')",
            "SELECT 1 FROM a WHERE SUBSTRING(x, 1) COLLATE NOCASE IN ('5', 6, '6', 'a', 1.5, '1.5', -2, '-2') AND nope(x) COLLATE NOCASE NOT IN ('5', 5)",
        ];
        yield 'list with expressions' => [
            "SELECT 1 FROM a WHERE n + 1 IN (1 + 1, n, '5') AND x IN (n + 1, 'a')",
            "SELECT 1 FROM a WHERE n + 1 IN (1 + 1, n, 5) AND x IN (n + 1, 'a')",
        ];
        yield 'string in a list of strings' => [
            "SELECT 1 FROM a WHERE '5' IN ('5', x) AND '5' IN (lt, x)",
            "SELECT 1 FROM a WHERE ('5' IN ('5', x) OR 5 IN ('5', x)) AND ('5' IN (lt, x) OR 5 IN (lt, x))",
        ];
        yield 'string in a list with numbers' => [
            "SELECT 1 FROM a WHERE '5' IN (5, x) AND '5' NOT IN (x, 6) AND '5' IN (x, n + 1)",
            "SELECT 1 FROM a WHERE ('5' IN (5, x) OR 5 IN (5, x)) AND ('5' NOT IN (x, 6) AND 5 NOT IN (x, 6)) AND ('5' IN (x, n + 1) OR 5 IN (x, n + 1))",
        ];
        yield 'list of rows' => [
            "SELECT 1 FROM a WHERE (n, x) IN ((1, '2'), (3, '4')) AND (n + 1, x) = (1, '2')",
            "SELECT 1 FROM a WHERE (n, x) IN ((1, '2'), (3, '4')) AND (n + 1, x) = (1, '2')",
        ];
        yield 'decimal division' => [
            'SELECT 5.5 / 2, a.n / 2, n / 2.5, 10 + n * 2 / 3, n / 2 / 2, n % 2 / 3 FROM a',
            'SELECT 5.5 / 2, a.n * 1.0 / 2 AS `a.n / 2`, n * 1.0 / 2.5 AS `n / 2.5`, 10 + n * 2 * 1.0 / 3 AS `10 + n * 2 / 3`, n * 1.0 / 2 * 1.0 / 2 AS `n / 2 / 2`, n % 2 * 1.0 / 3 AS `n % 2 / 3` FROM a',
        ];
        yield 'divisions with DIV' => [
            'SELECT 10 + n * 2 DIV 3, n MOD 2 + 1, 7 DIV 2 DIV 2 FROM a',
            'SELECT 10 + mysql_div(n * 2, 3) AS `10 + n * 2 DIV 3`, n % 2 + 1 AS `n MOD 2 + 1`, mysql_div(mysql_div(7, 2), 2) AS `7 DIV 2 DIV 2` FROM a',
        ];
        yield 'bits' => [
            "SELECT n & 1 = '1', n | 1 = '1', n << 1 = '2', n >> 1 = '2' FROM a",
            "SELECT n & 1 = 1 AS `n & 1 = '1'`, n | 1 = 1 AS `n | 1 = '1'`, n << 1 = 2 AS `n << 1 = '2'`, n >> 1 = 2 AS `n >> 1 = '2'` FROM a",
        ];
        yield 'signs' => [
            "SELECT -n > '5', - 5 < '6', ~n > '5', +n = '5', - -n > '5', -'5' > '6' FROM a",
            "SELECT -n > 5 AS `-n > '5'`, - 5 < 6 AS `- 5 < '6'`, ~n > 5 AS `~n > '5'`, +n = 5 AS `+n = '5'`, - -n > 5 AS `- -n > '5'`, -'5' > 6 AS `-'5' > '6'` FROM a",
        ];
        yield 'binary' => [
            "SELECT BINARY x > 5, BINARY x = '5' FROM a",
            "SELECT BINARY x + 0 > 5 AS `BINARY x > 5`, BINARY x = '5' FROM a",
        ];
        yield 'collation' => [
            "SELECT 1 FROM a WHERE x COLLATE utf8mb4_bin > 5 AND SUBSTRING(x, 1) COLLATE utf8mb4_bin = '5'",
            "SELECT 1 FROM a WHERE x COLLATE utf8mb4_bin + 0 > 5 AND SUBSTRING(x, 1) COLLATE utf8mb4_bin = '5'",
        ];
        yield 'two strings in a row' => [
            "SELECT 1 FROM a WHERE n + 1 = '1' '2' AND x = 'a' 'b' 'c'",
            "SELECT 1 FROM a WHERE n + 1 = '1' '2' + 0 AND x = 'a' 'b' 'c'",
        ];
        yield 'strings with a character set' => [
            "SELECT 1 FROM a WHERE n + 1 = _utf8mb4'5' AND x > N'5'",
            "SELECT 1 FROM a WHERE n + 1 = _utf8mb4'5' + 0 AND x > N'5'",
        ];
        yield 'string next to a word' => [
            "SELECT 1 FROM a WHERE'5'<n+1 AND n+1 BETWEEN'5'AND'7'",
            'SELECT 1 FROM a WHERE 5<n+1 AND n+1 BETWEEN 5 AND 7',
        ];
        yield 'dates' => [
            "SELECT 1 FROM a WHERE made > DATE '2024-01-05' AND made > TIMESTAMP'2024-01-05 10:00:00' AND x > 5",
            "SELECT 1 FROM a WHERE made > CONCAT('2024-01-05', ' 00:00:00') AND made > '2024-01-05 10:00:00' AND x + 0 > 5",
        ];
        yield 'functions with the name of a clause' => [
            "SELECT LEFT(x, 1) > 5, RIGHT (x, 1) > 5, REPLACE(x, 'a', 'b') > 5, INSERT(x, 1, 1, 'b') > 5, MOD(n, 2) = '1' FROM a",
            "SELECT LEFT(x, 1) + 0 > 5 AS `LEFT(x, 1) > 5`, RIGHT (x, 1) + 0 > 5 AS `RIGHT (x, 1) > 5`, REPLACE(x, 'a', 'b') + 0 > 5 AS `REPLACE(x, 'a', 'b') > 5`, INSERT(x, 1, 1, 'b') + 0 > 5 AS `INSERT(x, 1, 1, 'b') > 5`, MOD(n, 2) = 1 AS `MOD(n, 2) = '1'` FROM a",
        ];
        yield 'casts to numbers' => [
            "SELECT CAST(x AS SIGNED) > '5', cast(x as decimal(10, 2)) > '5', CONVERT(x, UNSIGNED) > '5', CAST(x AS UNSIGNED INTEGER) = '5' FROM a",
            "SELECT CAST(x AS SIGNED) > 5 AS `CAST(x AS SIGNED) > '5'`, ROUND(x, 2) > 5 AS `cast(x as decimal(10, 2)) > '5'`, CONVERT(x, UNSIGNED) > 5 AS `CONVERT(x, UNSIGNED) > '5'`, CAST(x AS UNSIGNED INTEGER) = 5 AS `CAST(x AS UNSIGNED INTEGER) = '5'` FROM a",
        ];
        yield 'casts to strings' => [
            "SELECT CAST(n AS CHAR) > 5, CAST(n AS CHAR(5)) = 5, CONVERT(x USING utf8mb4) > 5, CAST(CONCAT('REAL', x) AS CHAR) > '5' FROM a",
            "SELECT CAST(n AS CHAR) + 0 > 5 AS `CAST(n AS CHAR) > 5`, LEFT(CAST(n AS CHAR), 5) + 0 = 5 AS `CAST(n AS CHAR(5)) = 5`, CONVERT(x USING utf8mb4) + 0 > 5 AS `CONVERT(x USING utf8mb4) > 5`, CAST(CONCAT('REAL', x) AS CHAR) > '5' FROM a",
        ];
        yield 'nullif of several types' => [
            "SELECT NULLIF(n + 1, 'a') > '5', NULLIF(CONCAT(x), 1) > 5, NULLIF(n, n) FROM a",
            "SELECT CASE WHEN n + 1 = 'a' THEN NULL ELSE n + 1 END > 5 AS `NULLIF(n + 1, 'a') > '5'`, CASE WHEN CONCAT(x) + 0 = 1 THEN NULL ELSE CONCAT(x) END + 0 > 5 AS `NULLIF(CONCAT(x), 1) > 5`, NULLIF(n, n) FROM a",
        ];
        yield 'functions of strings and numbers' => [
            "SELECT CONCAT(x, n) > 5, LENGTH(x) > '5', NOPE(x) > '5', NOPE(x) > 5, NOW() > '5' FROM a",
            "SELECT CONCAT(x, n) + 0 > 5 AS `CONCAT(x, n) > 5`, LENGTH(x) > 5 AS `LENGTH(x) > '5'`, mysql_compare(quote(NOPE(x)), '5') > 0 AS `NOPE(x) > '5'`, NOPE(x) + 0 > 5 AS `NOPE(x) > 5`, NOW() > '5' FROM a",
        ];
        yield 'window' => [
            "SELECT ROW_NUMBER() OVER (ORDER BY n + 1 > '5') > '5', SUM(n) OVER w > '5' FROM a WINDOW w AS (PARTITION BY x)",
            "SELECT ROW_NUMBER() OVER (ORDER BY n + 1 > 5) > 5 AS `ROW_NUMBER() OVER (ORDER BY n + 1 > '5') > '5'`, SUM(n) OVER w > 5 AS `SUM(n) OVER w > '5'` FROM a WINDOW w AS (PARTITION BY x)",
        ];
        yield 'null and numbers' => [
            "SELECT COALESCE(NULL, n) > '5', COALESCE(NULL, NULL) > '5', COALESCE(NULL, x) > 5, IFNULL(TRUE, 1) > '5' FROM a",
            "SELECT COALESCE(NULL, n) > 5 AS `COALESCE(NULL, n) > '5'`, mysql_compare(quote(COALESCE(NULL, NULL)), '5') > 0 AS `COALESCE(NULL, NULL) > '5'`, COALESCE(NULL, x) + 0 > 5 AS `COALESCE(NULL, x) > 5`, IFNULL(TRUE, 1) > 5 AS `IFNULL(TRUE, 1) > '5'` FROM a",
        ];
        yield 'case with a condition as subject' => [
            "SELECT CASE n > 6 AND x WHEN '1' THEN 1 WHEN 0 THEN 2 END FROM a",
            "SELECT CASE WHEN (n > 6 AND x) = 1 THEN 1 WHEN (n > 6 AND x) = 0 THEN 2 END AS `CASE n > 6 AND x WHEN '1' THEN 1 WHEN 0 THEN 2 END` FROM a",
        ];
        yield 'case with conditions as values' => [
            "SELECT CASE n + 1 WHEN '1' THEN 1 WHEN n OR id THEN 2 ELSE 3 END > '5' FROM a",
            "SELECT CASE WHEN n + 1 = 1 THEN 1 WHEN n + 1 = (n OR id) THEN 2 ELSE 3 END > 5 AS `CASE n + 1 WHEN '1' THEN 1 WHEN n OR id THEN 2 ELSE 3 END > '5'` FROM a",
        ];
        yield 'case that needs nothing' => [
            "SELECT CASE n WHEN 1 THEN 'a' WHEN 2 THEN 'b' END, CASE x WHEN 'a' THEN 1 END > '5', CASE x WHEN 'a' THEN 'b' ELSE n END > '5' FROM a",
            "SELECT CASE n WHEN 1 THEN 'a' WHEN 2 THEN 'b' END, CASE x WHEN 'a' THEN 1 END > 5 AS `CASE x WHEN 'a' THEN 1 END > '5'`, CAST(CASE x WHEN 'a' THEN 'b' ELSE n END AS CHAR) > '5' AS `CASE x WHEN 'a' THEN 'b' ELSE n END > '5'` FROM a",
        ];
        yield 'case with spaces' => [
            "SELECT CASE  n + 1  WHEN  '5'  THEN  1  ELSE  2  END FROM a",
            "SELECT CASE  WHEN  n + 1 = 5  THEN  1  ELSE  2  END AS `CASE  n + 1  WHEN  '5'  THEN  1  ELSE  2  END` FROM a",
        ];
        yield 'case in a case' => [
            "SELECT CASE WHEN CASE WHEN n > 1 THEN 1 ELSE 0 END = '1' THEN 'a' ELSE 'b' END FROM a",
            "SELECT CASE WHEN CASE WHEN n > 1 THEN 1 ELSE 0 END = 1 THEN 'a' ELSE 'b' END AS `CASE WHEN CASE WHEN n > 1 THEN 1 ELSE 0 END = '1' THEN 'a' ELSE 'b' END` FROM a",
        ];
        yield 'range of an unknown value' => [
            "SELECT 1 FROM a WHERE SUBSTRING(x, 1) BETWEEN '4' AND '6' AND SUBSTRING(x, 1) NOT BETWEEN '4' AND '6' AND SUBSTRING(x, 1) BETWEEN 'a' AND '6' AND SUBSTRING(x, 1) BETWEEN '4' AND 'b'",
            "SELECT 1 FROM a WHERE SUBSTRING(x, 1) COLLATE NOCASE BETWEEN '4' AND '6' AND SUBSTRING(x, 1) COLLATE NOCASE NOT BETWEEN '4' AND '6' AND SUBSTRING(x, 1) COLLATE NOCASE BETWEEN 'a' AND '6' AND SUBSTRING(x, 1) COLLATE NOCASE BETWEEN '4' AND 'b'",
        ];
        yield 'range of a string' => [
            "SELECT 1 FROM a WHERE '5' BETWEEN n AND 10 AND '5' BETWEEN '1' AND x AND '5' BETWEEN 1 AND x AND 'a' BETWEEN 1 AND x",
            "SELECT 1 FROM a WHERE 5 BETWEEN n AND 10 AND '5' BETWEEN '1' AND x AND 5 BETWEEN 1 AND x + 0 AND 'a' BETWEEN 1 AND x",
        ];
        yield 'range with columns' => [
            "SELECT 1 FROM a WHERE n + 1 BETWEEN x AND 100 AND n BETWEEN x AND lt AND x BETWEEN 1 AND CONCAT(x, 0) AND n + 1 BETWEEN n AND '7'",
            'SELECT 1 FROM a WHERE n + 1 BETWEEN x + 0 AND 100 AND n BETWEEN x AND lt AND x + 0 BETWEEN 1 AND CONCAT(x, 0) + 0 AND n + 1 BETWEEN n AND 7',
        ];
        yield 'range of a date' => [
            "SELECT 1 FROM a WHERE made BETWEEN '2024-1-5' AND '2024-1-6' AND lt NOT BETWEEN '2024-1-5' AND NOW()",
            "SELECT 1 FROM a WHERE made BETWEEN '2024-01-05 00:00:00' AND '2024-01-06 00:00:00' AND lt NOT BETWEEN CONCAT('2024', '-1-5') AND NOW()",
        ];
        yield 'null-safe' => [
            "SELECT n <=> '5', x <=> 5, n + 1 <=> '5', '5' <=> n + 1, SUBSTRING(x, 1) <=> '5' FROM a",
            "SELECT COALESCE(n = '5', n IS NULL AND '5' IS NULL) AS `n <=> '5'`, COALESCE(x = 5, x IS NULL AND 5 IS NULL) AS `x <=> 5`, COALESCE(n + 1 = 5, n + 1 IS NULL AND '5' IS NULL) AS `n + 1 <=> '5'`, COALESCE(5 = n + 1, '5' IS NULL AND n + 1 IS NULL) AS `'5' <=> n + 1`, COALESCE(SUBSTRING(x, 1) = '5', SUBSTRING(x, 1) IS NULL AND '5' IS NULL) AS `SUBSTRING(x, 1) <=> '5'` FROM a",
        ];
        yield 'negation' => [
            'SELECT !n, ! n = 1, !(n > 1), !!n, !n + 1 FROM a',
            'SELECT (NOT n) AS `!n`, (NOT n) = 1 AS `! n = 1`, (NOT (n > 1)) AS `!(n > 1)`, (NOT (NOT n)) AS `!!n`, (NOT n) + 1 AS `!n + 1` FROM a',
        ];
        yield 'several comparisons' => [
            "SELECT n + 1 > '5' = '1', 1 = n + 1 > '5' FROM a",
            "SELECT n + 1 > 5 = 1 AS `n + 1 > '5' = '1'`, 1 = n + 1 > 5 AS `1 = n + 1 > '5'` FROM a",
        ];
        yield 'quantified' => [
            'SELECT 1 FROM a WHERE n = ANY (SELECT id FROM b) AND x > ALL (SELECT x FROM b)',
            'SELECT 1 FROM a WHERE n = ANY (SELECT id FROM b) AND x > ALL (SELECT x FROM b)',
        ];
        yield 'exists' => [
            'SELECT 1 FROM a WHERE EXISTS (SELECT 1 FROM b WHERE b.id = a.id AND b.name > 5) AND NOT EXISTS (SELECT 1 FROM b)',
            'SELECT 1 FROM a WHERE EXISTS (SELECT 1 FROM b WHERE b.id = a.id AND b.name + 0 > 5) AND NOT EXISTS (SELECT 1 FROM b)',
        ];
        yield 'subquery compared with a string' => [
            "SELECT 1 FROM b WHERE (SELECT COUNT(*) FROM a) > '5' AND (SELECT x FROM a LIMIT 1) > 5 AND (SELECT n, x FROM a LIMIT 1) = (1, '2')",
            "SELECT 1 FROM b WHERE (SELECT COUNT(*) FROM a) > 5 AND (SELECT x FROM a LIMIT 1) + 0 > 5 AND (SELECT n, x FROM a LIMIT 1) = (1, '2')",
        ];
        yield 'extract' => [
            "SELECT EXTRACT(YEAR FROM made) = '2024', TRIM(LEADING 'a' FROM x) > 5, x > 5 FROM a",
            "SELECT YEAR(made) = 2024 AS `EXTRACT(YEAR FROM made) = '2024'`, TRIM(LEADING 'a' FROM x) + 0 > 5 AS `TRIM(LEADING 'a' FROM x) > 5`, x + 0 > 5 AS `x > 5` FROM a",
        ];
        yield 'text column against text expression' => [
            "SELECT 1 FROM a WHERE x > CONCAT(n, '') AND n > CONCAT(x) AND n = CONCAT(x) AND CONCAT(x) = n",
            "SELECT 1 FROM a WHERE x > CONCAT(n, '') AND n > CONCAT(x) AND n = CONCAT(x) AND CONCAT(x) = n",
        ];
        yield 'delete' => [
            "DELETE FROM a WHERE x > 5 AND n + 1 = '5'",
            'DELETE FROM a WHERE x + 0 > 5 AND n + 1 = 5',
        ];
        yield 'delete of two tables' => [
            'DELETE a FROM a JOIN b ON b.a_id = a.id WHERE a.x > 5 AND b.x > 5',
            'DELETE a FROM a JOIN b ON b.a_id = a.id WHERE a.x + 0 > 5 AND b.x > 5',
        ];
        yield 'date in a list of a table in capitals' => [
            "SELECT 1 FROM Mixed WHERE NOTE IN ('2024-1-5') AND mixed.Note = '2024-1-5' AND nope.Note = '2024-1-5'",
            "SELECT 1 FROM Mixed WHERE NOTE IN (CONCAT('2024', '-1-5')) AND mixed.Note = CONCAT('2024', '-1-5') AND nope.Note = '2024-1-5'",
        ];
        yield 'date with two tables' => [
            "SELECT 1 FROM a, b WHERE name = '2024-1-5' AND day = '2024-1-5' AND x = '2024-1-5'",
            "SELECT 1 FROM a, b WHERE name = CONCAT('2024', '-1-5') AND day = '2024-01-05' AND x = CONCAT('2024', '-1-5')",
        ];
        // The collation of what is computed, and dates.
        yield 'union of an expression' => [
            "SELECT CONCAT(t, '') FROM c UNION SELECT t FROM c",
            "SELECT CONCAT(t, '') COLLATE NOCASE AS `CONCAT(t, '')` FROM c UNION SELECT t FROM c",
        ];
        yield 'union in lower case' => [
            "SELECT t FROM c union SELECT CONCAT(t, '') k FROM c",
            "SELECT t FROM c union SELECT CONCAT(t, '') COLLATE NOCASE k FROM c",
        ];
        yield 'union of three' => [
            "SELECT CONCAT(t, '') k FROM c UNION ALL SELECT t FROM c UNION SELECT CONCAT(t, '') FROM c",
            "SELECT CONCAT(t, '') COLLATE NOCASE k FROM c UNION ALL SELECT t FROM c UNION SELECT CONCAT(t, '') COLLATE NOCASE AS `CONCAT(t, '')` FROM c",
        ];
        yield 'union with all the rows' => [
            "SELECT CONCAT(t, '') FROM c UNION ALL SELECT CONCAT(t, '') FROM c WHERE num > '1' + 1",
            "SELECT CONCAT(t, '') FROM c UNION ALL SELECT CONCAT(t, '') FROM c WHERE num > '1' + 1",
        ];
        yield 'except and intersect of a text' => [
            "SELECT CONCAT(t, '') k FROM c EXCEPT SELECT t FROM c INTERSECT SELECT CONCAT(t, 'x') k FROM c",
            "SELECT CONCAT(t, '') COLLATE NOCASE k FROM c EXCEPT SELECT t FROM c INTERSECT SELECT CONCAT(t, 'x') COLLATE NOCASE k FROM c",
        ];
        yield 'union of queries in parentheses' => [
            "(SELECT CONCAT(t, '') k FROM c) UNION (SELECT t FROM c) ORDER BY k",
            "SELECT CONCAT(t, '') COLLATE NOCASE k FROM c UNION SELECT t FROM c ORDER BY k COLLATE NOCASE",
        ];
        yield 'union of queries in parentheses with all the rows' => [
            "(SELECT CONCAT(t, '') k FROM c) UNION ALL (SELECT CONCAT(t, '') k FROM c) ORDER BY 1",
            "SELECT CONCAT(t, '') k FROM c UNION ALL SELECT CONCAT(t, '') k FROM c ORDER BY 1",
        ];
        yield 'union in a table and not outside' => [
            "SELECT CONCAT(q.k, '') k FROM (SELECT CONCAT(t, '') k FROM c UNION SELECT t FROM c) q",
            "SELECT CONCAT(q.k, '') k FROM (SELECT CONCAT(t, '') COLLATE NOCASE k FROM c UNION SELECT t FROM c) q",
        ];
        yield 'union outside and not in a table' => [
            "SELECT CONCAT(q.k, '') k FROM (SELECT CONCAT(t, '') k FROM c) q UNION SELECT t FROM c",
            "SELECT CONCAT(q.k, '') COLLATE NOCASE k FROM (SELECT CONCAT(t, '') k FROM c) q UNION SELECT t FROM c",
        ];
        yield 'union of a binary column' => [
            "SELECT CONCAT(bin, '') k FROM c UNION SELECT bin FROM c",
            "SELECT CONCAT(bin, '') k FROM c UNION SELECT bin FROM c",
        ];
        yield 'distinct keeps its place' => [
            "SELECT DISTINCT SQL_NO_CACHE CONCAT(t, '') k, num FROM c WHERE t IN (SELECT CONCAT(t, '') FROM c)",
            "SELECT DISTINCT SQL_NO_CACHE CONCAT(t, '') COLLATE NOCASE k, num FROM c WHERE t IN (SELECT CONCAT(t, '') FROM c)",
        ];
        yield 'the position of a computed text' => [
            "SELECT num, CONCAT(t, '') k, 5 FROM c GROUP BY 2, 1, 3 ORDER BY 2 DESC, 1",
            "SELECT num, CONCAT(t, '') k, 5 FROM c GROUP BY 2 COLLATE NOCASE, 1, 3 ORDER BY 2 COLLATE NOCASE DESC, 1",
        ];
        yield 'window of a text' => [
            "SELECT ROW_NUMBER() OVER (PARTITION BY CONCAT(t, ''), num ORDER BY CONCAT(t, '') DESC) k, SUM(num) OVER (ORDER BY num) FROM c",
            "SELECT ROW_NUMBER() OVER (PARTITION BY CONCAT(t, '') COLLATE NOCASE, num ORDER BY CONCAT(t, '') COLLATE NOCASE DESC) k, SUM(num) OVER (ORDER BY num) FROM c",
        ];
        yield 'binary column and a computed text' => [
            "SELECT 1 FROM c WHERE bin = CONCAT(t, '') AND t = CONCAT(bin, '') AND CONCAT(bin, '') < t AND CONCAT(bin, '') = CONCAT(t, '')",
            "SELECT 1 FROM c WHERE bin = CONCAT(t, '') AND t COLLATE `BINARY` = CONCAT(bin, '') AND CONCAT(bin, '') COLLATE `BINARY` < t AND CONCAT(bin, '') = CONCAT(t, '')",
        ];
        yield 'binary column and its own values' => [
            "SELECT 1 FROM c WHERE CONCAT(bin, '') = 'a' AND CONCAT(bin, '') IN ('a', t) AND CONCAT(t, '') IN ('a', bin) AND CONCAT(t, '') BETWEEN 'a' AND bin",
            "SELECT 1 FROM c WHERE CONCAT(bin, '') = 'a' AND CONCAT(bin, '') IN ('a', t) AND CONCAT(t, '') IN ('a', bin) AND CONCAT(t, '') BETWEEN 'a' AND bin",
        ];
        yield 'binary column in a function' => [
            "SELECT CASE WHEN num THEN bin ELSE t END = t k, IF(num, t, '') = t l, (bin) = (CONCAT(t, '')) m FROM c",
            "SELECT CASE WHEN num THEN bin ELSE t END COLLATE `BINARY` = t k, IF(num, t, '') = t l, (bin) = (CONCAT(t, '')) m FROM c",
        ];
        yield 'binary column like' => [
            "SELECT 1 FROM c WHERE CONCAT(bin, '') LIKE 'a%' AND CONCAT(t, '') LIKE 'a%' AND CONCAT(bin, '') NOT LIKE 'a%' AND bin LIKE BINARY 'a%'",
            "SELECT 1 FROM c WHERE CONCAT(bin, '') LIKE BINARY 'a%' AND CONCAT(t, '') LIKE 'a%' AND CONCAT(bin, '') NOT LIKE BINARY 'a%' AND bin LIKE BINARY 'a%'",
        ];
        yield 'binary column by another name' => [
            "SELECT CONCAT(bin, '') k, CONCAT(t, '') l FROM c HAVING k = 'a' AND l = 'a'",
            "SELECT CONCAT(bin, '') k, CONCAT(t, '') l FROM c HAVING k = 'a' AND l COLLATE NOCASE = 'a'",
        ];
        yield 'collation in the statement' => [
            "SELECT 1 FROM c WHERE CONCAT(t, '') COLLATE utf8mb4_bin = t AND CONCAT(t, '') COLLATE utf8mb4_general_ci = bin AND BINARY t = CONCAT(t, '')",
            "SELECT 1 FROM c WHERE CONCAT(t, '') COLLATE utf8mb4_bin = t AND CONCAT(t, '') COLLATE utf8mb4_general_ci = bin AND BINARY t = CONCAT(t, '')",
        ];
        yield 'collation of a cast' => [
            "SELECT 1 FROM c WHERE CAST(t AS BINARY) = CONCAT(t, '') AND CAST(bin AS CHAR(2)) = 'a' AND CAST(t AS CHAR(2)) = 'a' AND CONVERT(bin USING utf8mb4) = t",
            "SELECT 1 FROM c WHERE CAST(t AS BINARY) = CONCAT(t, '') AND LEFT(CAST(bin AS CHAR), 2) COLLATE NOCASE = 'a' AND LEFT(CAST(t AS CHAR), 2) COLLATE NOCASE = 'a' AND CONVERT(bin USING utf8mb4) = t",
        ];
        yield 'texts written in other ways' => [
            "SELECT 1 FROM c WHERE x'41' = CONCAT(t, '') AND _utf8mb4'a' = CONCAT(t, '') AND N'a' = t",
            "SELECT 1 FROM c WHERE x'41' = CONCAT(t, '') AND _utf8mb4'a' COLLATE NOCASE = CONCAT(t, '') AND N'a' = t",
        ];
        yield 'functions that compare' => [
            "SELECT GREATEST(t, bin) k, LEAST(t, 'a') l, FIELD(t, bin, 'a') m, STRCMP(CONCAT(t, ''), bin) n FROM c",
            "SELECT GREATEST(t COLLATE `BINARY`, bin) k, LEAST(t, 'a') l, FIELD(t COLLATE `BINARY`, bin, 'a') m, STRCMP(CONCAT(t, '') COLLATE `BINARY`, bin) n FROM c",
        ];
        yield 'minimum of a binary column' => [
            "SELECT MIN(CONCAT(bin, '')) k, MAX(CONCAT(t, '') ) l, COUNT(DISTINCT CONCAT(bin, '')) m, COUNT(DISTINCT CONCAT(t, '')) n FROM c",
            "SELECT MIN(CONCAT(bin, '')) k, MAX(CONCAT(t, '') COLLATE NOCASE) l, COUNT(DISTINCT CONCAT(bin, '')) m, COUNT(DISTINCT CONCAT(t, '') COLLATE NOCASE) n FROM c",
        ];
        yield 'columns that hold dates' => [
            "SELECT 1 FROM c WHERE day < made AND made > day AND day < stamp AND made < stamp AND day <= day AND made < num",
            "SELECT 1 FROM c WHERE CONCAT(day, ' 00:00:00') < made AND made > CONCAT(day, ' 00:00:00') AND CONCAT(day, ' 00:00:00') < stamp AND made < stamp AND day <= day AND made < num",
        ];
        yield 'dates that are computed' => [
            "SELECT 1 FROM c WHERE DATE(made) = '2024-1-5' AND made = DATE(stamp) AND NOW() > '2024-1-5' AND LAST_DAY(day) < 20240105 AND CAST(stamp AS DATETIME) = '2024-1-5'",
            "SELECT 1 FROM c WHERE DATE(made) = '2024-01-05' AND made = CONCAT(DATE(stamp), ' 00:00:00') AND NOW() > '2024-01-05 00:00:00' AND LAST_DAY(day) < '2024-01-05' AND stamp = '2024-01-05 00:00:00'",
        ];
        yield 'dates that move' => [
            "SELECT 1 FROM c WHERE day + INTERVAL 1 DAY = '2024-1-5' AND day - INTERVAL 1 HOUR = '2024-1-5' AND DATE_ADD(made, INTERVAL num DAY) > '2024-1-5' AND SUBDATE('2024-01-09', INTERVAL 1 MINUTE) > made AND DATE_ADD('2024-01-09', INTERVAL 1 DAY) > made",
            "SELECT 1 FROM c WHERE day + INTERVAL 1 DAY = '2024-01-05' AND day - INTERVAL 1 HOUR = '2024-01-05 00:00:00' AND DATE_ADD(made, INTERVAL num DAY) > '2024-01-05 00:00:00' AND SUBDATE('2024-01-09', INTERVAL 1 MINUTE) > made AND CONCAT(DATE_ADD('2024-01-09', INTERVAL 1 DAY), ' 00:00:00') > made",
        ];
        yield 'dates with their type' => [
            "SELECT 1 FROM c WHERE made > DATE '2024-01-05' AND TIMESTAMP  '2024-01-05 00:00:00' = CONCAT(t, '') AND TIME(made) > '10:00'",
            "SELECT 1 FROM c WHERE made > CONCAT('2024-01-05', ' 00:00:00') AND '2024-01-05 00:00:00' = CONCAT(t, '') AND TIME(made) > '10:00'",
        ];
        yield 'dates as numbers' => [
            "SELECT day + 0 k, made * 1 l, CAST(day AS SIGNED) m, made - day n, -day o FROM c WHERE day + 1 > 20240105",
            "SELECT (DATE_FORMAT(day, '%Y%m%d') + 0) + 0 k, (DATE_FORMAT(made, '%Y%m%d%H%i%s') + 0) * 1 l, CAST((DATE_FORMAT(day, '%Y%m%d') + 0) AS SIGNED) m, (DATE_FORMAT(made, '%Y%m%d%H%i%s') + 0) - (DATE_FORMAT(day, '%Y%m%d') + 0) n, -(DATE_FORMAT(day, '%Y%m%d') + 0) o FROM c WHERE (DATE_FORMAT(day, '%Y%m%d') + 0) + 1 > 20240105",
        ];
        yield 'casts of dates' => [
            "SELECT CAST('2024-1-5' AS DATE) k, CAST(20240105 AS DATETIME) l, CAST('x' AS DATE) m, CAST(made AS TIME) n, CAST(day AS DATE) o, CAST(t AS DATETIME) p, CONVERT(made, DATE) q FROM c",
            "SELECT '2024-01-05' k, '2024-01-05 00:00:00' l, DATE('x') m, TIME(made) n, day o, DATE_FORMAT(t, '%Y-%m-%d %H:%i:%s') p, DATE(made) q FROM c",
        ];
        yield 'casts to a number' => [
            "SELECT CAST(num AS SIGNED) k, CAST(num * 1.5 AS SIGNED INTEGER) l, CAST(t AS UNSIGNED) m, CAST('5' AS SIGNED) n, CAST(1.5 AS SIGNED) o, CAST(7 AS SIGNED) p, CAST(1e3 AS SIGNED) q, CAST(t AS DECIMAL(10, 2)) r, CAST(num AS DECIMAL) s, CAST(t AS DOUBLE) u, CAST(num > 1 AND t AS SIGNED) v FROM c",
            "SELECT CAST(num AS SIGNED) k, CAST(ROUND(num * 1.5) AS SIGNED) l, CAST(t AS UNSIGNED) m, CAST('5' AS SIGNED) n, CAST(ROUND(1.5) AS SIGNED) o, CAST(7 AS SIGNED) p, CAST(ROUND(1e3) AS SIGNED) q, ROUND(t, 2) r, ROUND(num, 0) s, CAST(t AS DOUBLE) u, CAST(ROUND((num > 1 AND t)) AS SIGNED) v FROM c",
        ];
        yield 'more bits' => [
            "SELECT 1 | 2 & 3 k, 1 << 2 + 1 l, num ^ 2 * 3 m, (1 | 2) + 3 n, 5 - (3 | num) o, 1 & (2 | 4) p, ~num | 1 q, num | (num >> 1) & 7 r",
            'SELECT 1 | (2 & 3) k, 1 << 2 + 1 l, CAST(bitxor(CAST(num AS CHAR), CAST(2 AS CHAR)) AS SIGNED) * 3 m, (1 | 2) + 3 n, 5 - (3 | num) o, 1 & (2 | 4) p, ~num | 1 q, num | ((num >> 1) & 7) r',
        ];
        yield 'more signs' => [
            "SELECT -num k, - 5 l, +t m, -t > 5 n, -(num) o, - CONCAT(t, '1') p FROM c",
            "SELECT -num k, - 5 l, +t m, -t > 5 n, -(num) o, - CONCAT(t, '1') p FROM c",
        ];
        yield 'dates that are chosen' => [
            "SELECT 1 FROM c WHERE MAX(made) = '2024-1-5' AND COALESCE(day, NULL) = '2024-1-5' AND IF(num, day, day) = '2024-1-5' AND NULLIF(day, t) = '2024-1-5' AND GREATEST(day, made) = '2024-1-5' AND ELT(num, day) = '2024-1-5' AND IFNULL(t, day) = '2024-1-5'",
            "SELECT 1 FROM c WHERE MAX(made) = '2024-01-05 00:00:00' AND COALESCE(day, NULL) = '2024-01-05' AND IF(num, day, day) = '2024-01-05' AND NULLIF(day, t) = '2024-01-05' AND GREATEST(day, made) COLLATE NOCASE = CONCAT('2024', '-1-5') AND ELT(num, day) COLLATE NOCASE = CONCAT('2024', '-1-5') AND IFNULL(t, day) COLLATE NOCASE = CONCAT('2024', '-1-5')",
        ];
        yield 'dates of a case' => [
            "SELECT 1 FROM c WHERE CASE WHEN num THEN day ELSE NULL END = '2024-1-5' AND CASE WHEN num THEN day ELSE t END = '2024-1-5' AND CASE num WHEN 1 THEN made END = '2024-1-5'",
            "SELECT 1 FROM c WHERE CASE WHEN num THEN day ELSE NULL END = '2024-01-05' AND CASE WHEN num THEN day ELSE t END COLLATE NOCASE = CONCAT('2024', '-1-5') AND CASE num WHEN 1 THEN made END = '2024-01-05 00:00:00'",
        ];
        yield 'dates of a query' => [
            "SELECT 1 FROM c WHERE (SELECT MAX(day) FROM c) = '2024-1-5' AND made > (SELECT day FROM c LIMIT 1) AND (SELECT t FROM c LIMIT 1) = '2024-1-5' AND (SELECT CONCAT(t, '') FROM c LIMIT 1) = '2024-1-5' AND (SELECT day FROM c UNION SELECT day FROM c) = '2024-1-5'",
            "SELECT 1 FROM c WHERE (SELECT MAX(day) FROM c) = '2024-01-05' AND made > CONCAT((SELECT day FROM c LIMIT 1), ' 00:00:00') AND (SELECT t FROM c LIMIT 1) COLLATE NOCASE = CONCAT('2024', '-1-5') AND (SELECT CONCAT(t, '') FROM c LIMIT 1) COLLATE NOCASE = CONCAT('2024', '-1-5') AND (SELECT day FROM c UNION SELECT day FROM c) COLLATE NOCASE = '2024-1-5'",
        ];
        yield 'a date next to a computed text' => [
            "SELECT 1 FROM c WHERE CONCAT(day, '') = '2024-1-5' AND '2024-1-5' <> LOWER(t) AND CONCAT(day, '') IN ('2024-1-5', 'a') AND CONCAT(day, '') BETWEEN '2024-1-5' AND '2024-1-6' AND own(day) = '2024-1-5'",
            "SELECT 1 FROM c WHERE CONCAT(day, '') COLLATE NOCASE = CONCAT('2024', '-1-5') AND CONCAT('2024', '-1-5') COLLATE NOCASE <> LOWER(t) AND CONCAT(day, '') COLLATE NOCASE IN (CONCAT('2024', '-1-5'), 'a') AND CONCAT(day, '') COLLATE NOCASE BETWEEN CONCAT('2024', '-1-5') AND CONCAT('2024', '-1-6') AND own(day) COLLATE NOCASE = '2024-1-5'",
        ];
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
