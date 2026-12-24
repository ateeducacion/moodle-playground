<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\CannedAnswers;
use MysqlShim\Result;
use MysqlShim\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CannedAnswersTest extends TestCase
{
    private static function answer(string $sql, array $variables = []): ?Result
    {
        return (new CannedAnswers($variables))->answer($sql, SqlScanner::scan($sql));
    }

    /** @return iterable<string, array{string}> */
    public static function isolationProvider(): iterable
    {
        yield 'session' => ['SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED'];
        yield 'global' => ['set global transaction isolation level serializable'];
        yield 'bare' => ["  SET\tTRANSACTION ISOLATION LEVEL REPEATABLE READ;"];
        yield 'read only' => ['SET TRANSACTION READ ONLY'];
    }

    #[DataProvider('isolationProvider')]
    public function testIsolationLevelsAreAccepted(string $sql): void
    {
        $result = self::answer($sql);

        self::assertNotNull($result);
        self::assertFalse($result->hasRows);
        self::assertSame(0, $result->affectedRows);
    }

    /** @return iterable<string, array{string, string}> */
    public static function lockProvider(): iterable
    {
        yield 'get' => ["SELECT GET_LOCK('moodle-1', 5)", "GET_LOCK('moodle-1', 5)"];
        yield 'release' => ["select release_lock('a') ;", "release_lock('a')"];
        yield 'is free' => ["SELECT IS_FREE_LOCK ('a')", "IS_FREE_LOCK ('a')"];
        yield 'leading space' => ["\n SELECT  GET_LOCK('x)', 0)", "GET_LOCK('x)', 0)"];
        yield 'alias' => ["SELECT GET_LOCK('a', 5) AS locked", 'locked'];
        yield 'bare alias' => ["SELECT RELEASE_LOCK('a') `unlocked` ;", 'unlocked'];
    }

    #[DataProvider('lockProvider')]
    public function testNamedLocksAreAlwaysGranted(string $sql, string $column): void
    {
        $result = self::answer($sql);

        self::assertNotNull($result);
        self::assertTrue($result->hasRows);
        self::assertSame([$column], $result->columns);
        self::assertSame([[1]], $result->rows);
    }

    /** @return iterable<string, array{string}> */
    public static function notCannedProvider(): iterable
    {
        yield 'plain select' => ['SELECT 1'];
        yield 'isolation not at the start' => ['EXPLAIN SET TRANSACTION READ ONLY'];
        yield 'show variables not at the start' => ["EXPLAIN SHOW VARIABLES LIKE 'version'"];
        yield 'show variables with more after it' => ["SHOW VARIABLES LIKE 'version' WHERE 1"];
        yield 'lock inside a larger select' => ["SELECT GET_LOCK('a', 1), id FROM t"];
        yield 'lock with two aliases' => ["SELECT GET_LOCK('a', 1) AS a b"];
        yield 'lock with nested call' => ["SELECT GET_LOCK(CONCAT('a', 'b'), 1)"];
        yield 'lock name in a literal' => ["SELECT 'GET_LOCK(1)'"];
        yield 'set of something else' => ["SET SESSION sql_mode = 'TRANSACTION '"];
        yield 'set names' => ['SET NAMES utf8mb4'];
        yield 'transaction start' => ['START TRANSACTION'];
        yield 'unknown variable' => ["SHOW VARIABLES LIKE 'nope'"];
        yield 'unknown system variable' => ['SELECT @@nope'];
        yield 'show variables without filter' => ['SHOW VARIABLES'];
        yield 'show variables where' => ["SHOW VARIABLES WHERE Variable_name = 'version'"];
        yield 'two variables' => ['SELECT @@version, @@nope'];
        yield 'variable in a table query' => ['SELECT @@version FROM t'];
        yield 'not at the start' => ["EXPLAIN SELECT GET_LOCK('a', 1)"];
        yield 'a list that is not empty' => ["SHOW TABLES LIKE 'events'"];
        yield 'an empty list not at the start' => ['EXPLAIN SHOW TRIGGERS'];
        yield 'a longer word' => ['SHOW EVENTS_OF t'];
    }

    #[DataProvider('notCannedProvider')]
    public function testEverythingElseIsLeftAlone(string $sql): void
    {
        self::assertNull(self::answer($sql, ['version' => '8.4.0']));
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function emptyListProvider(): iterable
    {
        yield 'triggers' => ["SHOW TRIGGERS WHERE `Table` = 't'", 11, 'Trigger'];
        yield 'full triggers' => ['show full triggers', 11, 'Trigger'];
        yield 'events' => ['SHOW EVENTS', 15, 'Db'];
        yield 'procedures' => ["SHOW PROCEDURE STATUS WHERE Db = 'x'", 11, 'Db'];
        yield 'functions' => [' SHOW FUNCTION  STATUS', 11, 'Db'];
        yield 'status' => ['SHOW STATUS', 2, 'Variable_name'];
        yield 'global status' => ["SHOW GLOBAL STATUS LIKE 'Uptime'", 2, 'Variable_name'];
        yield 'session status' => ['SHOW SESSION STATUS', 2, 'Variable_name'];
        yield 'warnings' => ['SHOW WARNINGS', 3, 'Level'];
        yield 'errors' => ['SHOW ERRORS LIMIT 1', 3, 'Level'];
    }

    #[DataProvider('emptyListProvider')]
    public function testWhatDoesNotExistHereIsListedAsEmpty(string $sql, int $columns, string $first): void
    {
        $result = self::answer($sql);

        self::assertNotNull($result);
        self::assertTrue($result->hasRows);
        self::assertSame([], $result->rows);
        self::assertCount($columns, $result->columns);
        self::assertSame($first, $result->columns[0]);
    }

    public function testEmptyTablesOfTheInformationSchema(): void
    {
        self::assertStringStartsWith('(SELECT NULL AS TABLE_CATALOG, NULL AS TABLE_SCHEMA, ', (string) CannedAnswers::emptyTable('views'));
        self::assertStringEndsWith(', NULL AS COLLATION_CONNECTION WHERE 0)', (string) CannedAnswers::emptyTable('views'));
        self::assertNull(CannedAnswers::emptyTable('tables'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function showVariablesProvider(): iterable
    {
        yield 'plain' => ["SHOW VARIABLES LIKE 'innodb_file_per_table'", 'innodb_file_per_table', 'ON'];
        yield 'escaped underscore' => ["SHOW VARIABLES LIKE 'innodb\\_file\\_per\\_table'", 'innodb_file_per_table', 'ON'];
        yield 'session, upper case name' => ["show session variables like 'VERSION' ;", 'version', '8.4.0'];
        yield 'global' => ['SHOW GLOBAL VARIABLES LIKE "max_allowed_packet"', 'max_allowed_packet', '67108864'];
    }

    #[DataProvider('showVariablesProvider')]
    public function testShowVariablesAnswersKnownVariables(string $sql, string $name, string $value): void
    {
        $result = self::answer($sql, ['Innodb_File_Per_Table' => 'ON', 'version' => '8.4.0', 'max_allowed_packet' => 67108864]);

        self::assertNotNull($result);
        self::assertSame(['Variable_name', 'Value'], $result->columns);
        self::assertSame([[$name, $value]], $result->rows);
    }

    /** @return iterable<string, array{string, string}> */
    public static function systemVariableProvider(): iterable
    {
        yield 'bare' => ['SELECT @@default_storage_engine', '@@default_storage_engine'];
        yield 'alias' => ['SELECT @@default_storage_engine engine', 'engine'];
        yield 'as alias' => ['select @@DEFAULT_STORAGE_ENGINE as `engine`;', 'engine'];
        yield 'session scope' => ['SELECT @@session.default_storage_engine', '@@session.default_storage_engine'];
        yield 'global scope' => ['SELECT @@GLOBAL.default_storage_engine AS e', 'e'];
    }

    #[DataProvider('systemVariableProvider')]
    public function testSystemVariablesAreAnswered(string $sql, string $column): void
    {
        $result = self::answer($sql, ['default_storage_engine' => 'InnoDB']);

        self::assertNotNull($result);
        self::assertSame([$column], $result->columns);
        self::assertSame([['InnoDB']], $result->rows);
    }
}
