<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Calls;
use MysqlShim\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CallsTest extends TestCase
{
    /** @return iterable<string, array{string, list<string|null>, string}> */
    public static function callProvider(): iterable
    {
        yield 'greatest of numbers' => ['GREATEST', ['a', '2'], 'MAX(a, 2)'];
        yield 'greatest with a string' => ['GREATEST', ['a', "'2'"], "MAX(CAST(a AS TEXT), CAST('2' AS TEXT))"];
        yield 'least gives the first of two equal values' => ['LEAST', ['a', '2'], 'MIN(2, a)'];
        yield 'least of texts' => ['LEAST', ['f(a)', "'x'"], "MIN(CAST('x' AS TEXT) COLLATE NOCASE, CAST(f(a) AS TEXT))"];
        yield 'least with a collation' => ['LEAST', ['a COLLATE `BINARY`', "'x'", 'b'], "MIN(CAST(b AS TEXT) COLLATE `BINARY`, CAST('x' AS TEXT), CAST(a AS TEXT))"];
        yield 'greatest with a collation' => ['GREATEST', ['f(a) COLLATE `BINARY`', 'f(b)'], 'MAX(f(a) COLLATE `BINARY`, f(b))'];
        yield 'field with a collation' => ['FIELD', ['f(a) COLLATE `BINARY`', 'b'], 'CASE f(a) COLLATE `BINARY` WHEN b THEN 1 ELSE 0 END'];
        yield 'strcmp with a collation' => ['STRCMP', ['a COLLATE `BINARY`', 'b'], '((CAST(a COLLATE `BINARY` AS TEXT) > CAST(b AS TEXT)) - (CAST(a COLLATE `BINARY` AS TEXT) < CAST(b AS TEXT)))'];
        yield 'field looks numbers up as strings too' => ['FIELD', ['a', "'2'", '3.5', "'x'", 'b'], "CASE a WHEN '2' THEN 1 WHEN 2 THEN 1 WHEN 3.5 THEN 2 WHEN '3.5' THEN 2 WHEN 'x' THEN 3 WHEN b THEN 4 ELSE 0 END"];
        yield 'elt' => ['ELT', ['a', "'x'", 'b'], "CASE CAST(a AS INTEGER) WHEN 1 THEN 'x' WHEN 2 THEN b END"];
        yield 'part of a date' => ['DAYOFYEAR', ['a'], "CAST(STRFTIME('%j', a) AS INTEGER)"];
        yield 'unix time now' => ['UNIX_TIMESTAMP', [], "CAST(STRFTIME('%s', 'now') AS INTEGER)"];
        yield 'date format that SQLite has' => ['DATE_FORMAT', ['a', "'%Y-%m-%d %H:%i:%s %%'"], "STRFTIME('%Y-%m-%d %H:%M:%S %%', a)"];
        yield 'date format that SQLite lacks' => ['DATE_FORMAT', ['a', "'%d %b'"], "mysql_date_format(CAST(a AS TEXT), CAST('%d %b' AS TEXT))"];
        yield 'date format with a quote' => ['DATE_FORMAT', ['a', "'%Y''%m'"], "mysql_date_format(CAST(a AS TEXT), CAST('%Y''%m' AS TEXT))"];
        yield 'date format that is not a literal' => ['DATE_FORMAT', ['a', 'b'], 'mysql_date_format(CAST(a AS TEXT), CAST(b AS TEXT))'];
        yield 'unit of a difference' => ['TIMESTAMPDIFF', ['`SQL_TSI_day`', 'a', 'b'], "CAST(mysql_timestampdiff(CAST('DAY' AS TEXT), CAST(a AS TEXT), CAST(b AS TEXT)) AS INTEGER)"];
        yield 'last insert id' => ['LAST_INSERT_ID', [], 'CAST(mysql_last_insert_id() AS INTEGER)'];
        yield 'any value' => ['ANY_VALUE', ['a + 1'], '(a + 1)'];
        yield 'length in bytes' => ['LENGTH', ['a'], 'LENGTH(CAST(a AS BLOB))'];
    }

    /** @param list<string|null> $arguments */
    #[DataProvider('callProvider')]
    public function testTranslates(string $name, array $arguments, string $expected): void
    {
        self::assertSame($expected, Calls::sql($name, $arguments));
    }

    public function testTrimWithKeywords(): void
    {
        self::assertSame("mysql_trim(CAST('LEADING' AS TEXT), CAST('x' AS TEXT), CAST(a AS TEXT))", Calls::trim('leading', "'x'", 'a'));
        self::assertSame("mysql_trim(CAST('BOTH' AS TEXT), CAST(' ' AS TEXT), CAST(a AS TEXT))", Calls::trim('BOTH', null, 'a'));
    }

    /** @return iterable<string, array{string, list<string|null>}> */
    public static function otherProvider(): iterable
    {
        yield 'a function the translator knows' => ['CONCAT', ['a', 'b']];
        yield 'an argument that could not be translated' => ['MD5', [null]];
        yield 'a unit that does not exist' => ['TIMESTAMPDIFF', ['MICROSECOND', 'a', 'b']];
        foreach (['MD5' => 0, 'SHA2' => 1, 'LPAD' => 2, 'WEEK' => 3, 'LOCATE' => 1, 'GREATEST' => 1, 'LEAST' => 1, 'FIELD' => 1, 'ELT' => 1, 'STRCMP' => 1,
            'TRUNCATE' => 1, 'FROM_UNIXTIME' => 3, 'UNIX_TIMESTAMP' => 2, 'DATEDIFF' => 1, 'TIMESTAMPDIFF' => 2, 'LAST_DAY' => 0, 'DATE_FORMAT' => 1,
            'WEEKOFYEAR' => 0, 'QUARTER' => 0, 'DAYOFWEEK' => 0, 'WEEKDAY' => 0, 'INSTR' => 1, 'ISNULL' => 0, 'LCASE' => 0, 'UCASE' => 0, 'LENGTH' => 0,
            'SPACE' => 0, 'UUID' => 1, 'ANY_VALUE' => 2, 'SOUNDEX' => 2, 'FORMAT' => 3, 'JSON_UNQUOTE' => 2, 'LAST_INSERT_ID' => 1, 'YEAR' => 0, 'SUBSTRING_INDEX' => 4, 'CRC32' => 2] as $name => $count) {
            yield $name . ' with ' . $count . ' arguments' => [$name, array_fill(0, $count, 'a')];
        }
    }

    /** @param list<string|null> $arguments */
    #[DataProvider('otherProvider')]
    public function testLeavesTheRestToTheTranslator(string $name, array $arguments): void
    {
        self::assertNull(Calls::sql($name, $arguments));
    }

    /** Every function a call is translated to must exist. */
    public function testEveryPhpFunctionIsRegistered(): void
    {
        $pdo = mysql_shim_test_pdo();
        Functions::register($pdo);

        foreach (['MD5' => 1, 'SHA' => 1, 'SHA1' => 1, 'SHA2' => 2, 'SUBSTRING_INDEX' => 3, 'LPAD' => 3, 'RPAD' => 3, 'RIGHT' => 2, 'REPEAT' => 2, 'REVERSE' => 1,
            'STR_TO_DATE' => 2, 'CRC32' => 1, 'FIND_IN_SET' => 2, 'LOCATE' => 3, 'WEEK' => 2, 'TRUNCATE' => 2, 'SPACE' => 1, 'WEEKOFYEAR' => 1] as $name => $count) {
            $sql = 'SELECT ' . Calls::sql($name, array_fill(0, $count, 'NULL'));
            self::assertSame([null], $pdo->query($sql)->fetch(\PDO::FETCH_NUM), $sql);
        }
    }
}
