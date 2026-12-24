<?php

declare(strict_types=1);

namespace MysqlShim\Tests\Mysqli;

use MysqlShim\Engine;
use MysqlShim\Mysqli\Connection;
use MysqlShim\Mysqli\Result;
use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    private static function connection(): Connection
    {
        $connection = new Connection(Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]), '8.4.0-test');
        $connection->query('CREATE TABLE t (id BIGINT NOT NULL auto_increment, name VARCHAR(20) NOT NULL DEFAULT \'\','
            . ' score DOUBLE, note LONGTEXT, PRIMARY KEY (id), UNIQUE KEY t_name (name))');

        return $connection;
    }

    public function testANewConnectionIsClean(): void
    {
        $connection = new Connection(Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]), '8.4.0-test');

        self::assertSame('8.4.0-test', $connection->server_info);
        self::assertSame('', $connection->error);
        self::assertSame(0, $connection->errno);
        self::assertSame('00000', $connection->sqlstate);
        self::assertSame(0, $connection->insert_id);
        self::assertSame(0, $connection->affected_rows);
        self::assertNull($connection->connect_error);
        self::assertSame(0, $connection->connect_errno);
        self::assertSame(0, $connection->field_count);
    }

    public function testWritesReturnTrueAndSetCounters(): void
    {
        $connection = self::connection();

        self::assertTrue($connection->query("INSERT INTO t (name) VALUES ('a'), ('b')"));
        // The first one, like MySQL.
        self::assertSame(1, $connection->insert_id);
        self::assertSame(2, $connection->affected_rows);
        self::assertSame(0, $connection->field_count);

        self::assertTrue($connection->query("UPDATE t SET score = 1 WHERE name = 'a'"));
        self::assertSame(1, $connection->affected_rows);
        self::assertSame(0, $connection->insert_id);
    }

    public function testSelectReturnsAResultWithStringsLikeTheTextProtocol(): void
    {
        $connection = self::connection();
        $connection->query("INSERT INTO t (name, score, note) VALUES ('a', 1.5, NULL), ('b', 2, 'x')");

        $result = $connection->query('SELECT id, name, score, note FROM t ORDER BY id', Connection::USE_RESULT);

        self::assertInstanceOf(Result::class, $result);
        self::assertSame(2, $result->num_rows);
        self::assertSame(4, $result->field_count);
        self::assertSame(4, $connection->field_count);
        self::assertSame(2, $connection->affected_rows);
        self::assertSame(['id' => '1', 'name' => 'a', 'score' => '1.5', 'note' => null], $result->fetch_assoc());
        self::assertSame(['id' => '2', 'name' => 'b', 'score' => '2', 'note' => 'x'], $result->fetch_assoc());
        self::assertNull($result->fetch_assoc());
        self::assertNull($result->fetch_assoc());
    }

    public function testEveryFetchStyle(): void
    {
        $connection = self::connection();
        $connection->query("INSERT INTO t (name) VALUES ('a'), ('b'), ('c'), ('d')");
        $result = $connection->query('SELECT id, name FROM t ORDER BY id');

        self::assertSame(['1', 'a'], $result->fetch_row());
        $object = $result->fetch_object();
        self::assertInstanceOf(\stdClass::class, $object);
        self::assertSame(['id' => '2', 'name' => 'b'], (array) $object);
        self::assertSame([0 => '3', 'id' => '3', 1 => 'c', 'name' => 'c'], $result->fetch_array());
        self::assertSame(['4', 'd'], $result->fetch_array(Result::NUM));
        self::assertNull($result->fetch_row());
        self::assertNull($result->fetch_object());
        self::assertNull($result->fetch_array());

        self::assertTrue($result->data_seek(3));
        self::assertSame(['id' => '4', 'name' => 'd'], $result->fetch_array(Result::ASSOC));
        self::assertFalse($result->data_seek(4));
        self::assertFalse($result->data_seek(-1));
        self::assertTrue($result->data_seek(0));

        self::assertSame([['1', 'a'], ['2', 'b'], ['3', 'c'], ['4', 'd']], $result->fetch_all());
        self::assertSame([], $result->fetch_all());
        $result->data_seek(2);
        self::assertSame([['id' => '3', 'name' => 'c'], ['id' => '4', 'name' => 'd']], $result->fetch_all(Result::ASSOC));
        $result->data_seek(3);
        self::assertSame([[0 => '4', 'id' => '4', 1 => 'd', 'name' => 'd']], $result->fetch_all(Result::BOTH));
    }

    public function testDuplicateColumnNamesKeepTheLastValueByName(): void
    {
        $result = self::connection()->query("SELECT 'first' AS a, 'second' AS a");

        self::assertSame(['a' => 'second'], $result->fetch_assoc());
        $result->data_seek(0);
        self::assertSame(['first', 'second'], $result->fetch_row());
    }

    public function testClosingAResultReleasesItsRows(): void
    {
        $connection = self::connection();
        $connection->query("INSERT INTO t (name) VALUES ('a')");
        $result = $connection->query('SELECT id FROM t');

        $result->close();

        self::assertNull($result->fetch_assoc());
        self::assertSame(0, $result->num_rows);

        $again = $connection->query('SELECT id FROM t');
        $again->free();
        self::assertNull($again->fetch_row());
        $third = $connection->query('SELECT id FROM t');
        $third->free_result();
        self::assertNull($third->fetch_row());
    }

    public function testErrorsReturnFalseAndAreKeptUntilTheNextStatement(): void
    {
        $connection = self::connection();
        $connection->query("INSERT INTO t (name) VALUES ('a')");

        self::assertFalse($connection->query("INSERT INTO t (name) VALUES ('a')"));
        self::assertStringContainsString('UNIQUE constraint failed', $connection->error);
        self::assertSame('23000', $connection->sqlstate);
        self::assertNotSame(0, $connection->errno);
        self::assertSame(-1, $connection->affected_rows);
        self::assertSame(0, $connection->insert_id);

        self::assertFalse($connection->query('SELECT * FROM missing'));
        self::assertSame("Table 'missing' doesn't exist", $connection->error);
        self::assertSame(1146, $connection->errno);
        self::assertSame('42S02', $connection->sqlstate);

        self::assertInstanceOf(Result::class, $connection->query('SELECT 1'));
        self::assertSame('', $connection->error);
        self::assertSame(0, $connection->errno);
        self::assertSame('00000', $connection->sqlstate);
    }

    public function testMultiQueryRunsStatementsOneByOne(): void
    {
        $connection = self::connection();

        self::assertTrue($connection->multi_query(
            "INSERT INTO t (name) VALUES ('a;b');\n;\nINSERT INTO t (name) VALUES ('c') ; SELECT name FROM t ORDER BY id"
        ));
        self::assertSame(1, $connection->insert_id);
        self::assertFalse($connection->store_result());
        self::assertTrue($connection->more_results());
        self::assertSame(1, $connection->engine()->pdo()->query('SELECT COUNT(*) FROM t')->fetchColumn());

        self::assertTrue($connection->next_result());
        self::assertSame(2, $connection->insert_id);
        self::assertTrue($connection->more_results());

        self::assertTrue($connection->next_result());
        self::assertFalse($connection->more_results());
        $result = $connection->store_result();
        self::assertInstanceOf(Result::class, $result);
        self::assertSame([['a;b'], ['c']], $result->fetch_all());
        self::assertFalse($connection->store_result());

        self::assertFalse($connection->next_result());
    }

    public function testMultiQueryStopsAtTheFirstError(): void
    {
        $connection = self::connection();

        self::assertTrue($connection->multi_query(
            "INSERT INTO t (name) VALUES ('a'); INSERT INTO t (name) VALUES ('a'); INSERT INTO t (name) VALUES ('z')"
        ));
        self::assertTrue($connection->more_results());
        self::assertFalse($connection->next_result());
        self::assertStringContainsString('UNIQUE', $connection->error);
        self::assertFalse($connection->more_results());
        self::assertSame([['1']], $connection->query('SELECT COUNT(*) FROM t')->fetch_all());
    }

    public function testMultiQueryFailsWhenTheFirstStatementFails(): void
    {
        $connection = self::connection();

        self::assertFalse($connection->multi_query("SELECT * FROM missing; INSERT INTO t (name) VALUES ('a')"));
        self::assertSame(1146, $connection->errno);
        self::assertFalse($connection->more_results());
        self::assertSame([['0']], $connection->query('SELECT COUNT(*) FROM t')->fetch_all());
    }

    public function testAnEmptyMultiQueryIsAnError(): void
    {
        $connection = self::connection();

        self::assertFalse($connection->multi_query(" ; \n"));
        self::assertSame('Query was empty', $connection->error);
        self::assertSame(1065, $connection->errno);
        self::assertSame('42000', $connection->sqlstate);
        self::assertFalse($connection->more_results());
    }

    public function testANewQueryDropsPendingStatements(): void
    {
        $connection = self::connection();
        $connection->multi_query("SELECT 1; INSERT INTO t (name) VALUES ('a')");

        $connection->multi_query('SELECT 2');

        self::assertFalse($connection->more_results());
        self::assertSame([['2']], $connection->store_result()->fetch_all());
    }

    public function testEscapedStringsRoundTrip(): void
    {
        $connection = self::connection();
        $value = "it's a \"test\" \\ with\nnew\rline, nul\0 and ctrl-z\x1a %_";

        $escaped = $connection->real_escape_string($value);

        self::assertSame("it\\'s a \\\"test\\\" \\\\ with\\nnew\\rline, nul\\0 and ctrl-z\\Z %_", $escaped);
        self::assertSame($escaped, $connection->escape_string($value));
        self::assertTrue($connection->query("INSERT INTO t (name, note) VALUES ('k', '" . $connection->real_escape_string("it's \\ back\nslash") . "')"));
        self::assertSame([["it's \\ back\nslash"]], $connection->query('SELECT note FROM t')->fetch_all());
    }

    public function testHousekeepingCallsSucceed(): void
    {
        $connection = self::connection();

        self::assertTrue($connection->set_charset('utf8mb4'));
        self::assertSame('utf8mb4', $connection->character_set_name());
        self::assertTrue($connection->options(0, 5));
        self::assertTrue($connection->ping());
        self::assertTrue($connection->select_db('moodle'));
        self::assertSame('8.4.0-test', $connection->get_server_info());
        self::assertTrue($connection->close());
    }

    public function testTheEngineIsReachable(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);

        self::assertSame($engine, (new Connection($engine, 'x'))->engine());
    }

    public function testNumbersDoNotDependOnThePrecisionOfPhp(): void
    {
        $connection = self::connection();
        $connection->query("INSERT INTO t (name, score) VALUES ('a', 1234567890.1234567), ('b', 0.00001), ('c', 3)");
        $precision = ini_get('precision');
        try {
            // Moodle sets it.
            ini_set('precision', '14');
            self::assertSame(
                [['1234567890.1234567'], ['0.00001'], ['3']],
                $connection->query('SELECT score FROM t ORDER BY name')->fetch_all(),
            );
            // What is computed does not show the error of a float.
            self::assertSame([['0.3', '0.00001']], $connection->query('SELECT 0.1 + 0.2, MIN(score) FROM t')->fetch_all());
        } finally {
            ini_set('precision', $precision);
        }
    }
}
