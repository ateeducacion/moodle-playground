<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SqlScannerTest extends TestCase
{
    public function testPlainStatementIsCopiedUnchanged(): void
    {
        $scan = SqlScanner::scan('SELECT id FROM mdl_user WHERE id = 5');

        self::assertSame('SELECT id FROM mdl_user WHERE id = 5', $scan->sqlite);
        self::assertSame('SELECT id FROM mdl_user WHERE id = 5', $scan->skeleton);
        self::assertSame([], $scan->literals);
        self::assertFalse($scan->hasBackslash);
        self::assertTrue($scan->terminated);
    }

    public function testStringLiteralsAreMaskedInTheSkeleton(): void
    {
        $scan = SqlScanner::scan("SELECT * FROM t WHERE a = 'x' AND b = 'DIV'");

        self::assertSame('SELECT * FROM t WHERE a = ? AND b = ?', $scan->skeleton);
        self::assertSame(['x', 'DIV'], $scan->literals);
        self::assertSame("SELECT * FROM t WHERE a = 'x' AND b = 'DIV'", $scan->sqlite);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function literalProvider(): iterable
    {
        yield 'doubled quote' => ["'it''s'", "it's", "'it''s'"];
        yield 'backslash quote' => ["'it\\'s'", "it's", "'it''s'"];
        yield 'escaped backslash' => ["'a\\\\b'", 'a\\b', "'a\\b'"];
        yield 'newline escape' => ["'a\\nb'", "a\nb", "'a\nb'"];
        yield 'carriage return escape' => ["'a\\rb'", "a\rb", "'a\rb'"];
        yield 'tab escape' => ["'a\\tb'", "a\tb", "'a\tb'"];
        yield 'backspace escape' => ["'a\\bb'", "a\x08b", "'a\x08b'"];
        yield 'ctrl-z escape' => ["'a\\Zb'", "a\x1ab", "'a\x1ab'"];
        yield 'unknown escape drops the backslash' => ["'a\\qb'", 'aqb', "'aqb'"];
        yield 'percent keeps the backslash' => ["'a\\%b'", 'a\\%b', "'a\\%b'"];
        yield 'underscore keeps the backslash' => ["'a\\_b'", 'a\\_b', "'a\\_b'"];
        yield 'double quoted string' => ['"say ""hi"""', 'say "hi"', "'say \"hi\"'"];
        yield 'double quoted with apostrophe' => ['"it\'s"', "it's", "'it''s'"];
        yield 'escaped double quote' => ['"a\\"b"', 'a"b', "'a\"b'"];
        yield 'empty string' => ["''", '', "''"];
        yield 'multibyte' => ["'ñandú'", 'ñandú', "'ñandú'"];
    }

    #[DataProvider('literalProvider')]
    public function testMysqlLiteralsBecomeSqliteLiterals(string $mysql, string $value, string $sqlite): void
    {
        $scan = SqlScanner::scan('SELECT ' . $mysql . ' AS v');

        self::assertSame([$value], $scan->literals);
        self::assertSame('SELECT ' . $sqlite . ' AS v', $scan->sqlite);
        self::assertSame('SELECT ? AS v', $scan->skeleton);
    }

    public function testBackslashInALiteralIsReported(): void
    {
        self::assertTrue(SqlScanner::scan("SELECT 'a\\\\b'")->hasBackslash);
        self::assertTrue(SqlScanner::scan("SELECT 'a\\_b'")->hasBackslash);
        self::assertFalse(SqlScanner::scan("SELECT 'a\\nb'")->hasBackslash);
    }

    public function testNulByteCannotGoStraightToSqlite(): void
    {
        $scan = SqlScanner::scan("SELECT 'a\\0b'");

        self::assertNull($scan->sqlite);
        self::assertTrue($scan->terminated);
        self::assertSame(["a\0b"], $scan->literals);
        self::assertSame('SELECT ?', $scan->skeleton);
    }

    public function testRawNulByteCannotGoStraightToSqlite(): void
    {
        self::assertNull(SqlScanner::scan("SELECT 'a\0b'")->sqlite);
    }

    /** @return iterable<string, array{string}> */
    public static function unterminatedProvider(): iterable
    {
        yield 'single quote' => ["SELECT 'abc"];
        yield 'double quote' => ['SELECT "abc'];
        yield 'trailing backslash' => ["SELECT 'abc\\"];
        yield 'backtick' => ['SELECT `abc'];
        yield 'block comment' => ['SELECT 1 /* never closed'];
    }

    #[DataProvider('unterminatedProvider')]
    public function testUnterminatedTokensCannotGoStraightToSqlite(string $sql): void
    {
        $scan = SqlScanner::scan($sql);

        self::assertNull($scan->sqlite);
        self::assertFalse($scan->terminated);
        self::assertStringStartsWith('SELECT ', $scan->skeleton);
    }

    public function testBacktickIdentifiersAreKept(): void
    {
        $scan = SqlScanner::scan("SELECT `a``b`, `it's` FROM `t` WHERE x = 'y'");

        self::assertSame("SELECT `a``b`, `it's` FROM `t` WHERE x = 'y'", $scan->sqlite);
        self::assertSame("SELECT `a``b`, `it's` FROM `t` WHERE x = ?", $scan->skeleton);
        self::assertSame(['y'], $scan->literals);
    }

    /** @return iterable<string, array{string, string}> */
    public static function commentProvider(): iterable
    {
        yield 'dash comment' => ["SELECT 1 -- it's a comment\nFROM t", "SELECT 1  \nFROM t"];
        yield 'dash comment at end' => ['SELECT 1 -- done', 'SELECT 1  '];
        yield 'dash comment before end of input' => ['SELECT 1 --', 'SELECT 1  '];
        yield 'dash comment with a tab' => ["SELECT 1 --\tx\n+ 2", "SELECT 1  \n+ 2"];
        yield 'single minus' => ['SELECT 5 - 3', 'SELECT 5 - 3'];
        yield 'minus at the end' => ['SELECT 5 -', 'SELECT 5 -'];
        yield 'hash comment' => ["SELECT 1 # it's\nFROM t", "SELECT 1  \nFROM t"];
        yield 'hash comment at end' => ['SELECT 1 # done', 'SELECT 1  '];
        yield 'block comment' => ["SELECT /* it's */ 1", 'SELECT   1'];
        yield 'division' => ['SELECT 6 / 2', 'SELECT 6 / 2'];
        yield 'slash at the end' => ['SELECT 6 /', 'SELECT 6 /'];
    }

    #[DataProvider('commentProvider')]
    public function testCommentsAreReplacedBySpaces(string $sql, string $expected): void
    {
        $scan = SqlScanner::scan($sql);

        self::assertSame($expected, $scan->sqlite);
        self::assertSame($expected, $scan->skeleton);
        self::assertSame([], $scan->literals);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function twoDashesProvider(): iterable
    {
        yield 'a negative number' => ['SELECT 5--3', 'SELECT 5- -3', 'SELECT 5--3'];
        yield 'a negative column' => [
            'DELETE FROM t WHERE a > b--c AND id = 9',
            'DELETE FROM t WHERE a > b- -c AND id = 9',
            'DELETE FROM t WHERE a > b--c AND id = 9',
        ];
        yield 'three dashes' => ['SELECT 5---3', 'SELECT 5- - -3', 'SELECT 5---3'];
        yield 'a dash, then a comment' => ["SELECT 5--- 3\n1", "SELECT 5-  \n1", "SELECT 5- \n1"];
        yield 'two dashes before a literal' => ["SELECT 5--'3'", "SELECT 5- -'3'", 'SELECT 5--?'];
        yield 'two dashes at the very end' => ['SELECT 5 --', 'SELECT 5  ', 'SELECT 5  '];
    }

    /**
     * MySQL reads two dashes as a comment only before whitespace; SQLite always does.
     */
    #[DataProvider('twoDashesProvider')]
    public function testTwoDashesThatAreNotACommentAreSeparatedForSqlite(string $sql, string $sqlite, string $skeleton): void
    {
        $scan = SqlScanner::scan($sql);

        self::assertSame($sqlite, $scan->sqlite);
        self::assertSame($skeleton, $scan->skeleton);
    }

    /** @return iterable<string, array{string}> */
    public static function executableCommentProvider(): iterable
    {
        yield 'versioned' => ['SELECT /*!40001 SQL_NO_CACHE */ 1'];
        yield 'optimizer hint' => ['SELECT /*+ NO_MERGE(t) */ 1 FROM t'];
    }

    #[DataProvider('executableCommentProvider')]
    public function testExecutableCommentsCannotGoStraightToSqlite(string $sql): void
    {
        $scan = SqlScanner::scan($sql);

        self::assertNull($scan->sqlite);
        self::assertSame($sql, $scan->skeleton);
    }

    public function testScanningContinuesAfterEachToken(): void
    {
        $scan = SqlScanner::scan("INSERT INTO `t` (a, b) VALUES ('x', \"y\") /* c */ -- d\n; SELECT 'z'");

        self::assertSame("INSERT INTO `t` (a, b) VALUES ('x', 'y')    \n; SELECT 'z'", $scan->sqlite);
        self::assertSame("INSERT INTO `t` (a, b) VALUES (?, ?)    \n; SELECT ?", $scan->skeleton);
        self::assertSame(['x', 'y', 'z'], $scan->literals);
    }

    /** @return iterable<string, array{string, string}> */
    public static function quoteProvider(): iterable
    {
        yield 'plain' => ['abc', "'abc'"];
        yield 'empty' => ['', "''"];
        yield 'apostrophe' => ["it's", "'it''s'"];
        yield 'backslash' => ['a\\b', "'a\\\\b'"];
        yield 'nul' => ["a\0b", "'a\\0b'"];
        yield 'kept wildcard escape' => ['100\\%', "'100\\\\%'"];
        yield 'double quote and newline' => ["say \"hi\"\n", "'say \"hi\"\n'"];
        yield 'backslash before apostrophe' => ["\\'", "'\\\\'''"];
    }

    #[DataProvider('quoteProvider')]
    public function testQuoteWritesAMysqlLiteralThatScansBack(string $value, string $literal): void
    {
        self::assertSame($literal, SqlScanner::quote($value));
        self::assertSame([$value], SqlScanner::scan('SELECT ' . $literal)->literals);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function splitProvider(): iterable
    {
        yield 'single' => ['SELECT 1', ['SELECT 1']];
        yield 'two' => ['SELECT 1; SELECT 2', ['SELECT 1', 'SELECT 2']];
        yield 'trailing semicolon' => ['SELECT 1;', ['SELECT 1']];
        yield 'empty statements' => [" ;; SELECT 1 ;\n ; ", ['SELECT 1']];
        yield 'semicolon in string' => ["SELECT 'a;b'; SELECT 2", ["SELECT 'a;b'", 'SELECT 2']];
        yield 'semicolon in double quoted string' => ['SELECT "a;b"; SELECT 2', ['SELECT "a;b"', 'SELECT 2']];
        yield 'semicolon in identifier' => ['SELECT `a;b`; SELECT 2', ['SELECT `a;b`', 'SELECT 2']];
        yield 'semicolon in comments' => ["SELECT 1 /* a;b */ -- c;d\n# e;f\n; SELECT 2", ["SELECT 1 /* a;b */ -- c;d\n# e;f", 'SELECT 2']];
        yield 'escaped quote' => ["SELECT 'a\\';b'; SELECT 2", ["SELECT 'a\\';b'", 'SELECT 2']];
        yield 'unterminated string keeps the rest' => ["SELECT 1; SELECT 'a;b", ['SELECT 1', "SELECT 'a;b"]];
        yield 'empty' => ['', []];
        yield 'only whitespace' => [" \n\t ", []];
    }

    /** @param list<string> $expected */
    #[DataProvider('splitProvider')]
    public function testSplitSeparatesStatements(string $sql, array $expected): void
    {
        self::assertSame($expected, SqlScanner::split($sql));
    }
}
