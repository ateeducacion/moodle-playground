<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Engine;
use MysqlShim\PassthroughPolicy;
use MysqlShim\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PassthroughPolicyTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function directProvider(): iterable
    {
        yield 'text that ends in a date' => ["SELECT * FROM t WHERE d = 'since 2024-1-5'", 'SELECT'];
        yield 'text that starts with a date' => ["SELECT * FROM t WHERE d = '2024-1-5 onwards'", 'SELECT'];
        yield 'select' => ['SELECT id, name FROM mdl_user WHERE id = 5', 'SELECT'];
        yield 'lowercase select' => ['select * from mdl_user', 'SELECT'];
        yield 'leading whitespace' => ["\n\t  SELECT 1", 'SELECT'];
        yield 'parenthesised select' => ['(SELECT 1) UNION (SELECT 2)', 'SELECT'];
        yield 'string literal with risky words' => ["SELECT * FROM t WHERE a = 'x || y DIV z @ CAST('", 'SELECT'];
        yield 'aggregates' => ['SELECT COUNT(*), SUM(a), MAX(a), MIN(a), AVG(a) FROM t GROUP BY b HAVING COUNT(*) > 1', 'SELECT'];
        yield 'count of a literal' => ["SELECT COUNT('x') FROM t", 'SELECT'];
        yield 'common functions' => ["SELECT COALESCE(a, 'x'), LOWER(a), UPPER(a), ABS(b), NULLIF(a, b), IFNULL(a, b) FROM t", 'SELECT'];
        yield 'datetime' => ["SELECT * FROM t WHERE d = '2024-01-05 10:20:30' OR d = '0000-00-00 00:00:00'", 'SELECT'];
        yield 'comparison made by our function' => ["SELECT * FROM t WHERE mysql_compare(quote(a), '5') > 0", 'SELECT'];
        yield 'string functions' => ["SELECT SUBSTR(a, 1, 2), SUBSTRING(a, 2), REPLACE(a, 'x', 'y'), TRIM(a), LTRIM(a), RTRIM(a), ROUND(b, 2) FROM t", 'SELECT'];
        yield 'subquery and in list' => ['SELECT * FROM t WHERE id IN (1, 2) AND EXISTS (SELECT 1 FROM u WHERE u.t = t.id) AND NOT (a = 1 OR (b = 2))', 'SELECT'];
        yield 'derived table and join' => ['SELECT x.id FROM (SELECT id FROM t) x JOIN u ON (u.id = x.id) LEFT JOIN v USING (id)', 'SELECT'];
        yield 'case expression' => ["SELECT CASE WHEN (a = 1) THEN (2) ELSE (3) END FROM t ORDER BY (a), b DESC", 'SELECT'];
        yield 'distinct and limit' => ['SELECT DISTINCT (a) FROM t ORDER BY a LIMIT 5, 10', 'SELECT'];
        yield 'backtick identifiers' => ['SELECT `t`.`id` FROM `t` WHERE `t`.`a` = 1', 'SELECT'];
        yield 'collation' => ["SELECT * FROM t WHERE a = 'x' COLLATE utf8mb4_bin", 'SELECT'];
        yield 'like with a literal' => ["SELECT * FROM t WHERE a LIKE 'x%'", 'SELECT'];
        yield 'not like with a literal' => ["SELECT * FROM t WHERE a NOT LIKE 'x%' AND b LIKE '%y'", 'SELECT'];
        yield 'like with explicit escape' => ["SELECT * FROM t WHERE a LIKE 'x\\\\_%' ESCAPE '\\\\'", 'SELECT'];
        yield 'like expression with escape' => ["SELECT * FROM t WHERE a LIKE b ESCAPE '|'", 'SELECT'];
        yield 'canonical date' => ["SELECT * FROM t WHERE d = '2024-01-05'", 'SELECT'];
        yield 'date with trailing text' => ["SELECT * FROM t WHERE d = '2024-01-05 junk'", 'SELECT'];
        yield 'two digit year' => ["SELECT * FROM t WHERE d = '24-01-05'", 'SELECT'];
        yield 'digits that are not a date' => ["SELECT * FROM t WHERE d = '12345678'", 'SELECT'];
        yield 'short date-like text' => ["SELECT * FROM t WHERE d = '1-2-3'", 'SELECT'];
        yield 'insert' => ["INSERT INTO mdl_user (a, b) VALUES ('x', 5)", 'INSERT'];
        yield 'insert with backticks' => ["INSERT INTO `mdl_user` (`a`,`b`) VALUES('x',5)", 'INSERT'];
        yield 'multi-row insert' => ["insert into t (a) values (1), (2)", 'INSERT'];
        yield 'update' => ["UPDATE mdl_user SET a = 'x', b = b + 1 WHERE id = 5", 'UPDATE'];
        yield 'delete' => ['DELETE FROM mdl_user WHERE id = 5', 'DELETE'];
        yield 'delete everything' => ['DELETE FROM mdl_user', 'DELETE'];
        yield 'trailing semicolon' => ['SELECT 1;', 'SELECT'];
    }

    #[DataProvider('directProvider')]
    public function testStatementsThatMayRunOnSqliteUnchanged(string $sql, string $kind): void
    {
        self::assertSame($kind, PassthroughPolicy::directKind(SqlScanner::scan($sql)));
    }

    /** @return iterable<string, array{string}> */
    public static function translatedProvider(): iterable
    {
        yield 'short date with time' => ["SELECT * FROM t WHERE d > '2024-1-5 3:04:05'"];
        yield 'empty' => [''];
        yield 'ddl' => ['CREATE TABLE t (id INT)'];
        yield 'show' => ['SHOW TABLES'];
        yield 'set' => ["SET NAMES utf8mb4"];
        yield 'transaction' => ['START TRANSACTION'];
        yield 'begin' => ['BEGIN'];
        yield 'replace' => ['REPLACE INTO t (a) VALUES (1)'];
        yield 'with' => ['WITH x AS (SELECT 1) SELECT * FROM x'];
        yield 'keyword prefix is not a keyword' => ['SELECTED'];
        yield 'two statements' => ['SELECT 1; SELECT 2'];
        yield 'nul byte' => ["SELECT 'a\\0b'"];
        yield 'executable comment' => ['SELECT /*!40001 SQL_NO_CACHE */ 1'];
        yield 'pipes are OR in MySQL' => ['SELECT a || b FROM t'];
        yield 'double ampersand' => ['SELECT a && b FROM t'];
        yield 'null-safe equal' => ['SELECT a <=> b FROM t'];
        yield 'assignment' => ['SELECT @a := 1'];
        yield 'system variable' => ['SELECT @@version'];
        yield 'bitwise xor' => ['SELECT a ^ b FROM t'];
        yield 'xor' => ['SELECT a XOR b FROM t'];
        yield 'div' => ['SELECT a DIV b FROM t'];
        yield 'mod' => ['SELECT a MOD b FROM t'];
        yield 'regexp' => ["SELECT * FROM t WHERE a REGEXP '^x'"];
        yield 'rlike' => ["SELECT * FROM t WHERE a RLIKE '^x'"];
        yield 'binary' => ["SELECT * FROM t WHERE BINARY a = 'x'"];
        yield 'cast' => ['SELECT CAST(a AS SIGNED) FROM t'];
        yield 'convert' => ['SELECT CONVERT(a, SIGNED) FROM t'];
        yield 'interval' => ['SELECT a + INTERVAL 1 DAY FROM t'];
        yield 'dual' => ['SELECT 1 FROM DUAL'];
        yield 'insert ignore' => ['INSERT IGNORE INTO t (a) VALUES (1)'];
        yield 'on duplicate key' => ['INSERT INTO t (a) VALUES (1) ON DUPLICATE KEY UPDATE a = 2'];
        yield 'straight join' => ['SELECT * FROM t STRAIGHT_JOIN u'];
        yield 'partition' => ['SELECT * FROM t PARTITION (p0)'];
        yield 'sql modifiers' => ['SELECT SQL_CALC_FOUND_ROWS * FROM t'];
        yield 'for update' => ['SELECT * FROM t WHERE id = 1 FOR UPDATE'];
        yield 'for update with a newline' => ["SELECT * FROM t FOR\nUPDATE"];
        yield 'lock in share mode' => ['SELECT * FROM t LOCK IN SHARE MODE'];
        yield 'use index' => ['SELECT * FROM t USE INDEX (i)'];
        yield 'force key' => ['SELECT * FROM t FORCE KEY (i)'];
        yield 'into outfile' => ["SELECT * INTO OUTFILE '/tmp/x' FROM t"];
        yield 'into dumpfile' => ["SELECT * INTO DUMPFILE '/tmp/x' FROM t"];
        yield 'hex number' => ['SELECT 0x41'];
        yield 'bit number' => ['SELECT 0b01'];
        yield 'hex string' => ["SELECT x'41'"];
        yield 'bit string' => ["SELECT b'01'"];
        yield 'national string' => ["SELECT N'a'"];
        yield 'charset introducer' => ["SELECT _utf8mb4'a'"];
        yield 'charset introducer with a space' => ["SELECT _binary 'a'"];
        yield 'adjacent strings' => ["SELECT 'a' 'b'"];
        yield 'date literal' => ["SELECT DATE '2024-01-05'"];
        yield 'time literal' => ["SELECT TIME'10:00:00'"];
        yield 'timestamp literal' => ["SELECT TIMESTAMP '2024-01-05 10:00:00'"];
        yield 'information schema' => ['SELECT * FROM information_schema.tables'];
        yield 'mysql schema' => ['SELECT * FROM mysql.user'];
        yield 'performance schema' => ['SELECT * FROM performance_schema.threads'];
        yield 'translator tables' => ['SELECT * FROM _wp_sqlite_global_variables'];
        yield 'sqlite catalog' => ['SELECT * FROM sqlite_master'];
        yield 'sqlite function' => ['SELECT sqlite_version()'];
        yield 'odbc escape' => ["SELECT {d '2024-01-05'}"];
        yield 'unknown function' => ['SELECT CONCAT(a, b) FROM t'];
        yield 'date function' => ['SELECT NOW()'];
        yield 'group concat' => ['SELECT GROUP_CONCAT(a) FROM t'];
        yield 'window function' => ['SELECT COUNT(*) OVER (PARTITION BY a) FROM t'];
        yield 'function with a space before the parenthesis' => ['SELECT RAND () FROM t'];
        yield 'unpadded date' => ["SELECT * FROM t WHERE d = '2024-1-5'"];
        yield 'iso date' => ["SELECT * FROM t WHERE d = '2024-01-05T10:00:00Z'"];
        yield 'datetime that does not exist' => ["SELECT * FROM t WHERE d = '2024-13-05 10:20:30'"];
        yield 'length, which counts bytes' => ['SELECT LENGTH(a) FROM t'];
        yield 'instr, which ignores case' => ["SELECT INSTR(a, 'x') FROM t"];
        yield 'datetime with single digits' => ["SELECT * FROM t WHERE d = '2024-01-05 1:2:3'"];
        yield 'like with a backslash and no escape' => ["SELECT * FROM t WHERE a LIKE 'x\\\\_%'"];
        yield 'like against an expression' => ['SELECT * FROM t WHERE a LIKE b'];
        yield 'one like of two lacks an escape' => ["SELECT * FROM t WHERE a LIKE 'x\\\\_' ESCAPE '|' AND b LIKE 'y\\\\_'"];
        yield 'insert from select' => ['INSERT INTO t (a) SELECT a FROM u'];
        yield 'insert without column list' => ['INSERT INTO t VALUES (1)'];
        yield 'insert set' => ['INSERT INTO t SET a = 1'];
        yield 'insert into qualified table' => ['INSERT INTO db.t (a) VALUES (1)'];
        yield 'multi-table update' => ['UPDATE t JOIN u ON u.id = t.id SET t.a = 1'];
        yield 'update with alias' => ['UPDATE t x SET x.a = 1'];
        yield 'multi-table delete' => ['DELETE t FROM t JOIN u ON u.id = t.id'];
        yield 'delete with alias' => ['DELETE FROM t x WHERE x.id = 1'];
        yield 'delete with order' => ['DELETE FROM t ORDER BY id LIMIT 1'];
    }

    #[DataProvider('translatedProvider')]
    public function testStatementsThatNeedTheTranslator(string $sql): void
    {
        self::assertNull(PassthroughPolicy::directKind(SqlScanner::scan($sql)));
    }

    /** @return iterable<string, array{string, string, string, list<string>}> */
    public static function targetProvider(): iterable
    {
        yield 'insert' => ["INSERT INTO mdl_user (a, b) VALUES ('x', 5)", 'INSERT', 'mdl_user', ['a', 'b']];
        yield 'insert with backticks and case' => ["insert  into `Mdl_User`(`A` ,B)values('x',5)", 'INSERT', 'Mdl_User', ['a', 'b']];
        yield 'update' => ['UPDATE mdl_user SET a = 1', 'UPDATE', 'mdl_user', []];
        yield 'update with backticks' => ["update `Mdl_User`\nset a = 1", 'UPDATE', 'Mdl_User', []];
        yield 'delete' => ['DELETE FROM mdl_user WHERE id = 1', 'DELETE', 'mdl_user', []];
        yield 'delete with backticks' => ['delete from `Mdl_User`', 'DELETE', 'Mdl_User', []];
    }

    /** @param list<string> $columns */
    #[DataProvider('targetProvider')]
    public function testWriteTargetIsExtracted(string $sql, string $kind, string $table, array $columns): void
    {
        $scan = SqlScanner::scan($sql);

        self::assertSame($kind, PassthroughPolicy::directKind($scan));
        self::assertSame(['table' => $table, 'columns' => $columns], PassthroughPolicy::writeTarget($kind, $scan->skeleton));
    }

    /** @return iterable<string, array{string, string}> */
    public static function noTargetProvider(): iterable
    {
        yield 'delete with limit' => ['DELETE', 'DELETE FROM mdl_user WHERE id > ? LIMIT 5'];
        yield 'delete with lower case limit' => ['DELETE', 'delete from mdl_user where id > ? limit 5'];
        yield 'delete with order' => ['DELETE', 'DELETE FROM mdl_user WHERE id > ? ORDER BY id'];
        yield 'update with limit' => ['UPDATE', 'UPDATE mdl_user SET a = ? LIMIT 1'];
        yield 'update with order' => ['UPDATE', "UPDATE mdl_user SET a = ? order\tby id"];
        yield 'insert from a select' => ['INSERT', 'INSERT INTO mdl_user (a) SELECT a FROM t'];
        yield 'insert without columns' => ['INSERT', 'INSERT INTO mdl_user VALUES (?)'];
        yield 'update of two tables' => ['UPDATE', 'UPDATE a, b SET a.x = b.x'];
        yield 'delete with join' => ['DELETE', 'DELETE a FROM a JOIN b ON a.id = b.id'];
        yield 'not a write' => ['SELECT', 'SELECT 1'];
        yield 'unknown kind' => ['REPLACE', 'REPLACE INTO mdl_user (a) VALUES (?)'];
    }

    #[DataProvider('noTargetProvider')]
    public function testWritesThatAreNotASimpleTarget(string $kind, string $skeleton): void
    {
        self::assertNull(PassthroughPolicy::writeTarget($kind, $skeleton));
    }

    public function testAnInsertFromASortedSelectKeepsItsTarget(): void
    {
        self::assertSame(
            ['table' => 'mdl_user', 'columns' => ['a']],
            PassthroughPolicy::writeTarget('INSERT', 'INSERT INTO mdl_user (a) VALUES ((SELECT a FROM t ORDER BY a LIMIT 1))')
        );
    }

    public function testSelectHasNoWriteTarget(): void
    {
        self::assertNull(PassthroughPolicy::writeTarget('SELECT', 'SELECT 1'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function dateProvider(): iterable
    {
        yield 'date' => ['2024-01-05', false];
        yield 'date without zeros' => ['2024-1-05', true];
        yield 'day without zeros' => ['2024-01-5', true];
        yield 'date that does not exist' => ['2024-13-45', false];
        yield 'datetime' => ['2024-01-05 10:20:30', false];
        yield 'datetime without zeros' => ['2024-01-05 1:20:30', true];
        yield 'datetime that does not exist' => ['2024-01-05 25:20:30', true];
        yield 'zero datetime' => ['0000-00-00 00:00:00', false];
        yield 'ISO 8601' => ['2024-01-05T10:20:30Z', true];
        yield 'ISO 8601 without a zone' => ['2024-01-05T10:20:30', false];
        yield 'ISO 8601 without a zone, that does not exist' => ['2024-13-05T10:20:30', false];
        yield 'datetime with a zone' => ['2024-01-05 10:20:30Z', false];
        yield 'line break at the end' => ["2024-01-05\n", true];
        yield 'text before' => ['x2024-1-5', false];
        yield 'text after' => ['2024-1-5x', false];
        yield 'number' => ['5', false];
    }

    #[DataProvider('dateProvider')]
    public function testStringsThatTheTranslatorChanges(string $literal, bool $changes): void
    {
        self::assertSame($changes, PassthroughPolicy::changesAsDate($literal));
        // The translator itself is the reference.
        $stored = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => false])
            ->query("SELECT '" . $literal . "'")->rows[0][0];
        self::assertSame($changes, $stored !== $literal);
    }
}
