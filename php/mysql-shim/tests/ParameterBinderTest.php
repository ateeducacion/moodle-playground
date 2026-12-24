<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\ParameterBinder;
use MysqlShim\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParameterBinderTest extends TestCase
{
    /** @return iterable<string, array{string, array<int|string, mixed>, string}> */
    public static function bindProvider(): iterable
    {
        yield 'no parameters' => ["SELECT '?' FROM t", [], "SELECT '?' FROM t"];
        yield 'positional from one' => ['SELECT ?, ?', [1 => 'a', 2 => 5], "SELECT 'a', 5"];
        yield 'positional from zero' => ['SELECT ?, ?', ['a', 5], "SELECT 'a', 5"];
        yield 'named' => ['SELECT :a, :b_2, :a', ['a' => 1, 'b_2' => 'x'], "SELECT 1, 'x', 1"];
        yield 'named with colon keys' => ['SELECT :a', [':a' => 'x'], "SELECT 'x'"];
        yield 'placeholders in literals are data' => [
            "SELECT '?', \"a :b\", `c?`, ? /* ? :d */ -- ?\n, :e # ?",
            [1 => 'x', 'e' => 'y'],
            "SELECT '?', \"a :b\", `c?`, 'x' /* ? :d */ -- ?\n, 'y' # ?",
        ];
        yield 'not a named placeholder' => ['SELECT a::b, c := 1, 10:30, x:y, :z', ['z' => 1], 'SELECT a::b, c := 1, 10:30, x:y, 1'];
        yield 'operators that look like comments' => ['SELECT 4 - ? / ? -?', [1 => 1, 2 => 2, 3 => 3], 'SELECT 4 - 1 / 2 -3'];
        yield 'unterminated literal' => ["SELECT ?, 'abc ?", [1 => 1], "SELECT 1, 'abc ?"];
        yield 'values are not scanned again' => ['SELECT ?, ?', [1 => '?', 2 => ':a'], "SELECT '?', ':a'"];
    }

    /** @param array<int|string, mixed> $params */
    #[DataProvider('bindProvider')]
    public function testBind(string $sql, array $params, string $expected): void
    {
        self::assertSame($expected, ParameterBinder::bind($sql, $params));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function literalProvider(): iterable
    {
        yield 'null' => [null, 'NULL'];
        yield 'true' => [true, '1'];
        yield 'false' => [false, '0'];
        yield 'int' => [-42, '-42'];
        yield 'float' => [1.5, '1.5'];
        yield 'float that needs every digit' => [0.1 + 0.2, '0.30000000000000004'];
        yield 'whole float' => [2.0, '2.0'];
        yield 'infinite' => [INF, 'NULL'];
        yield 'not a number' => [NAN, 'NULL'];
        yield 'string' => ["it's \\ here", "'it''s \\\\ here'"];
        yield 'numeric string stays a string' => ['007', "'007'"];
        yield 'stringable' => [new \Exception('x'), null];
    }

    #[DataProvider('literalProvider')]
    public function testLiteral(mixed $value, ?string $expected): void
    {
        if ($expected === null) {
            self::assertStringStartsWith("'Exception: x", ParameterBinder::literal($value));

            return;
        }
        self::assertSame($expected, ParameterBinder::literal($value));
    }

    public function testBinaryValuesAreWrittenInHex(): void
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, "\x00\xff'");
        rewind($stream);

        self::assertSame("x'00ff27'", ParameterBinder::literal("\x00\xff'", true));
        self::assertSame("x''", ParameterBinder::literal('', true));
        self::assertSame("'\\0\xff'''", ParameterBinder::literal($stream));
        self::assertSame('NULL', ParameterBinder::literal(null, true));
        self::assertSame('SELECT x\'6162\', \'ab\'', ParameterBinder::bind('SELECT ?, ?', [1 => 'ab', 2 => 'ab'], [1 => true]));
        self::assertSame('SELECT x\'6162\'', ParameterBinder::bind('SELECT :b', ['b' => 'ab'], ['b' => true]));
    }

    /** @return iterable<string, array{string, array<int|string, mixed>, string}> */
    public static function missingProvider(): iterable
    {
        yield 'positional' => ['SELECT ?, ?', [1 => 'a'], 'No value was bound to parameter ? number 2'];
        yield 'named' => ['SELECT :a, :b', ['a' => 1], 'No value was bound to parameter :b'];
    }

    /** @param array<int|string, mixed> $params */
    #[DataProvider('missingProvider')]
    public function testAMissingValueIsAnError(string $sql, array $params, string $message): void
    {
        try {
            ParameterBinder::bind($sql, $params);
            self::fail('A missing parameter must be reported.');
        } catch (QueryException $e) {
            self::assertSame($message, $e->getMessage());
            self::assertSame('HY093', $e->sqlState);
            self::assertSame(2031, $e->errno);
        }
    }
}
