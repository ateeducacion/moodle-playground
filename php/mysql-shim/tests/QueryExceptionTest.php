<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\QueryException;
use MysqlShim\Result;
use PHPUnit\Framework\TestCase;

final class QueryExceptionTest extends TestCase
{
    private static function pdoException(string $message, ?array $info): \PDOException
    {
        $e = new \PDOException($message);
        $e->errorInfo = $info;

        return $e;
    }

    public function testDefaultsAreTheGenericMysqlError(): void
    {
        $e = new QueryException('Something failed');

        self::assertSame('Something failed', $e->getMessage());
        self::assertSame('HY000', $e->sqlState);
        self::assertSame(1105, $e->errno);
        self::assertSame(0, $e->getCode());
        self::assertNull($e->getPrevious());
    }

    public function testAnErrorWithoutDetailsKeepsItsMessage(): void
    {
        $previous = self::pdoException('could not open the file', null);
        $e = QueryException::from($previous);

        self::assertSame('could not open the file', $e->getMessage());
        self::assertSame('HY000', $e->sqlState);
        self::assertSame(1105, $e->errno);
        self::assertSame($previous, $e->getPrevious());
    }

    public function testDriverDetailsWinOverTheMessage(): void
    {
        $e = QueryException::from(self::pdoException('SQLSTATE[42S02]: wrapped', ['42S02', 1146, "Table 'x' doesn't exist"]));

        self::assertSame("Table 'x' doesn't exist", $e->getMessage());
        self::assertSame('42S02', $e->sqlState);
        self::assertSame(1146, $e->errno);
    }

    public function testPartialDetailsAreReadOneByOne(): void
    {
        $state = QueryException::from(self::pdoException('only a state', ['42000']));
        self::assertSame(['only a state', '42000', 1105], [$state->getMessage(), $state->sqlState, $state->errno]);

        $code = QueryException::from(self::pdoException('state and code', ['42000', '7']));
        self::assertSame(['state and code', '42000', 7], [$code->getMessage(), $code->sqlState, $code->errno]);

        $noState = QueryException::from(self::pdoException('no state', [1 => 9, 2 => 'detail']));
        self::assertSame(['detail', 'HY000', 9], [$noState->getMessage(), $noState->sqlState, $noState->errno]);

        $numbers = QueryException::from(self::pdoException('numbers', [23000, 5, 404]));
        self::assertSame(['404', '23000', 5], [$numbers->getMessage(), $numbers->sqlState, $numbers->errno]);
    }

    public function testOnlyConstraintErrorsBecomeMysqlConstraintErrors(): void
    {
        $unique = QueryException::from(self::pdoException('x', ['23000', 19, 'UNIQUE constraint failed: t.a']));
        self::assertSame(1062, $unique->errno);

        $primary = QueryException::from(self::pdoException('x', ['23000', 19, 'PRIMARY KEY constraint failed: t.id']));
        self::assertSame(1062, $primary->errno);

        $notNull = QueryException::from(self::pdoException('x', ['23000', 19, 'NOT NULL constraint failed: t.a']));
        self::assertSame(1048, $notNull->errno);

        $foreign = QueryException::from(self::pdoException('x', ['23000', 19, 'FOREIGN KEY constraint failed']));
        self::assertSame(1451, $foreign->errno);

        self::assertSame(1452, QueryException::from(self::pdoException('x', ['23000', 19, 'FOREIGN KEY constraint failed']), 'INSERT')->errno);
        self::assertSame(1062, QueryException::from(self::pdoException('x', ['23000', 19, 'UNIQUE constraint failed: t.a']), 'INSERT')->errno);
        $other = QueryException::from(self::pdoException('x', ['23000', 19, 'CHECK constraint failed: t']));
        self::assertSame(19, $other->errno);

        // The same words in another kind of error mean nothing.
        $syntax = QueryException::from(self::pdoException('x', ['HY000', 1, 'near "UNIQUE constraint failed": syntax error']));
        self::assertSame([1064, '42000'], [$syntax->errno, $syntax->sqlState]);
    }

    public function testAResultThatOnlyReportsCompletionIsEmpty(): void
    {
        $done = Result::done();

        self::assertFalse($done->hasRows);
        self::assertSame(0, $done->affectedRows);
        self::assertSame(0, $done->insertId);
        self::assertSame([], $done->rows);
        self::assertSame([], $done->columns);
    }
}
