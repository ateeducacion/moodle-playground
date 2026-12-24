<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FunctionsTest extends TestCase
{
    private static function value(string $expression): mixed
    {
        $pdo = mysql_shim_test_pdo();
        Functions::register($pdo);

        return $pdo->query('SELECT ' . $expression)->fetchColumn();
    }

    public function testLowerAndUpperFoldEveryScript(): void
    {
        self::assertSame('öne ñandú', self::value("LOWER('ÖNE Ñandú')"));
        self::assertSame('ÖNE ÑANDÚ', self::value("UPPER('öne ñandú')"));
        self::assertNull(self::value('LOWER(NULL)'));
        self::assertNull(self::value('UPPER(NULL)'));
        self::assertSame('12', self::value('LOWER(12)'));
        self::assertSame('1.5', self::value('UPPER(1.5)'));
    }

    public function testBitwiseXor(): void
    {
        self::assertSame('9', self::value("bitxor('10', '3')"));
        self::assertSame('5', self::value("bitxor('6', 3)"));
        self::assertSame('0', self::value('bitxor(7, 7)'));
        self::assertSame('4611686018427387905', self::value("bitxor('4611686018427387904', '1')"));
        self::assertNull(self::value('bitxor(NULL, 3)'));
        self::assertNull(self::value('bitxor(3, NULL)'));
    }

    public function testMysqlComparison(): void
    {
        $compare = static fn (string $left, string $right): mixed => self::value(
            "mysql_compare(quote($left), $right)"
        );

        // A number against a string that holds a number: by value.
        self::assertSame(0, $compare('3', "'3'"));
        self::assertSame(1, $compare('10', "'9'"));
        self::assertSame(-1, $compare('2', "'10'"));
        self::assertSame(0, $compare('1.5', "'1.50'"));
        self::assertSame(-1, $compare('1.25', "'1.5'"));
        self::assertSame(0, $compare('12', "'12abc'"));
        self::assertSame(0, $compare('0', "'abc'"));
        self::assertSame(1, $compare('9007199254740993', "'9007199254740992'"));
        self::assertSame(-1, $compare('9007199254740992', "'9007199254740993'"));
        self::assertSame(0, $compare('3000000000', "' 3000000000 '"));
        self::assertSame(-1, $compare('-5', "'-4'"));
        self::assertSame(0, $compare('7', '7'));
        self::assertSame(0, $compare('1e30', "'1e30'"));
        // Two strings: as strings.
        self::assertSame(0, $compare("'12'", "'12'"));
        self::assertSame(-1, $compare("'012'", "'12'"));
        self::assertSame(1, $compare("'9'", "'10'"));
        self::assertSame(1, $compare("'b'", "'a'"));
        self::assertSame(1, $compare("x'62'", "'a'"));
        self::assertSame(0, $compare("'it''s'", "'it''s'"));
        self::assertSame(-1, $compare("x''", "'a'"));
        // NULL is unknown.
        self::assertNull($compare('NULL', "'1'"));
        self::assertNull($compare('1', 'NULL'));
    }

    public function testMysqlComparisonWithARange(): void
    {
        $between = static fn (string $left, string $low, string $high): mixed => self::value(
            "mysql_compare(quote($left), $low, $high)"
        );

        self::assertSame(-1, $between('4', "'5'", "'10'"));
        self::assertSame(0, $between('5', "'5'", "'10'"));
        self::assertSame(0, $between('7', "'5'", "'10'"));
        self::assertSame(0, $between('10', "'5'", "'10'"));
        self::assertSame(1, $between('11', "'5'", "'10'"));
        // As strings, "7" is after "10".
        self::assertSame(1, $between("'7'", "'10'", "'5'"));
        self::assertSame(0, $between("'3'", "'10'", "'5'"));
        // Nothing is inside a range that ends before it starts.
        self::assertSame(1, $between('7', "'5'", "'3'"));
        self::assertSame(1, $between('5', "'5'", "'3'"));
        self::assertSame(-1, $between('4', "'5'", "'3'"));
        self::assertNull($between('NULL', "'1'", "'2'"));
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function textFunctionProvider(): iterable
    {
        yield 'null in any argument' => ["mysql_lpad('a', NULL, '0')", null];
        yield 'sha2 default length' => ["mysql_sha2('a', '0')", hash('sha256', 'a')];
        yield 'sha2 224' => ["mysql_sha2('a', '224')", hash('sha224', 'a')];
        yield 'sha2 384' => ["mysql_sha2('a', '384')", hash('sha384', 'a')];
        yield 'sha2 of another length' => ["mysql_sha2('a', '100')", null];
        yield 'substring_index past the end' => ["mysql_substring_index('a.b', '.', '5')", 'a.b'];
        yield 'substring_index past the start' => ["mysql_substring_index('a.b', '.', '-5')", 'a.b'];
        yield 'substring_index with a long delimiter' => ["mysql_substring_index('a--b--c', '--', '-1')", 'c'];
        yield 'lpad to nothing' => ["mysql_lpad('a', '0', '0')", ''];
        yield 'lpad to a negative length' => ["mysql_lpad('a', '-1', '0')", null];
        yield 'lpad to the same length' => ["mysql_lpad('ab', '2', '')", 'ab'];
        yield 'lpad with nothing' => ["mysql_lpad('ab', '3', '')", null];
        yield 'lpad with part of the padding' => ["mysql_lpad('ñ', '4', 'xy')", 'xyxñ'];
        yield 'rpad to a negative length' => ["mysql_rpad('a', '-1', '0')", null];
        yield 'rpad cuts' => ["mysql_rpad('año', '2', '0')", 'añ'];
        yield 'rpad with part of the padding' => ["mysql_rpad('ñ', '4', 'xy')", 'ñxyx'];
        yield 'right of a negative length' => ["mysql_right('abc', '-1')", ''];
        yield 'reverse of accents' => ["mysql_reverse('año')", 'oña'];
        yield 'locate ignores case' => ["mysql_locate('Ñ', 'año ñu')", '2'];
        yield 'locate from a position' => ["mysql_locate('ñ', 'año ñu', '3')", '5'];
        yield 'locate at the position' => ["mysql_locate('o', 'año', '3')", '3'];
        yield 'locate from before the start' => ["mysql_locate('a', 'abc', '0')", '0'];
        yield 'locate from past the end' => ["mysql_locate('a', 'abc', '5')", '0'];
        yield 'locate nothing just past the end' => ["mysql_locate('', 'abc', '4')", '4'];
        yield 'locate what is not there' => ["mysql_locate('x', 'abc')", '0'];
        yield 'find_in_set ignores case' => ["mysql_find_in_set('B', 'a,b')", '2'];
        yield 'find_in_set in an empty list' => ["mysql_find_in_set('', '')", '0'];
        yield 'find_in_set of an empty item' => ["mysql_find_in_set('', 'a,,b')", '2'];
        yield 'find_in_set is not numeric' => ["mysql_find_in_set('1', '01,1')", '2'];
        yield 'truncate keeps large numbers' => ["mysql_truncate('12345678901234567.899', '1')", '12345678901234567.80'];
        yield 'truncate an exponent' => ["mysql_truncate('1.5e3', '0')", '1500.0'];
        yield 'truncate a small number' => ["mysql_truncate('.57', '1')", '0.50'];
        yield 'truncate more digits than there are' => ["mysql_truncate('99', '-3')", '0'];
        yield 'truncate to tens' => ["mysql_truncate('-199', '-1')", '-190'];
        yield 'truncate text' => ["mysql_truncate('abc', '1')", '0.0'];
        yield 'timestampdiff of what is not a date' => ["mysql_timestampdiff('DAY', 'x', '2024-01-01')", null];
        yield 'timestampdiff to what is not a date' => ["mysql_timestampdiff('DAY', '2024-01-01', '2024-02-31')", null];
        yield 'timestampdiff backwards in months' => ["mysql_timestampdiff('MONTH', '2024-03-15', '2024-01-16')", '-1'];
        yield 'timestampdiff counts the time' => ["mysql_timestampdiff('MONTH', '2024-01-15 10:00:00', '2024-02-15 09:59:59')", '0'];
        yield 'timestampdiff of a full month' => ["mysql_timestampdiff('MONTH', '2024-01-15 10:00:00', '2024-02-15 10:00:00')", '1'];
        yield 'timestampdiff in years' => ["mysql_timestampdiff('YEAR', '2000-01-01', '2024-01-01')", '24'];
        yield 'week of what is not a date' => ["mysql_week('x')", null];
        yield 'str_to_date with a two-digit year' => ["mysql_str_to_date('70-01-02', '%y-%m-%d')", '1970-01-02'];
        yield 'str_to_date with a two-digit year of this century' => ["mysql_str_to_date('69-01-02', '%y-%m-%d')", '2069-01-02'];
        yield 'str_to_date with noon' => ["mysql_str_to_date('2024-01-02 12:05 PM', '%Y-%m-%d %h:%i %p')", '2024-01-02 12:05:00'];
        yield 'str_to_date with midnight' => ["mysql_str_to_date('2024-01-02 12:05 am', '%Y-%m-%d %h:%i %p')", '2024-01-02 00:05:00'];
        yield 'str_to_date with only a time' => ["mysql_str_to_date('10:20:30', '%T')", '10:20:30'];
        yield 'str_to_date with microseconds' => ["mysql_str_to_date('10:20:30.5', '%H:%i:%s.%f')", '10:20:30.500000'];
        yield 'str_to_date with the name of a month' => ["mysql_str_to_date('december 24 2026', '%M %d %Y')", '2026-12-24'];
        yield 'str_to_date with a specifier it cannot read' => ["mysql_str_to_date('1', '%q')", null];
        yield 'str_to_date with the same specifier twice' => ["mysql_str_to_date('1 1', '%d %d')", null];
        yield 'str_to_date without a date' => ["mysql_str_to_date('%', '%%')", null];
        yield 'str_to_date with a month that does not exist' => ["mysql_str_to_date('2024-13-01', '%Y-%m-%d')", null];
        yield 'str_to_date with month zero' => ["mysql_str_to_date('2024-00-01', '%Y-%m-%d')", null];
        yield 'str_to_date with a day that does not exist' => ["mysql_str_to_date('2024-01-32', '%Y-%m-%d')", null];
        yield 'str_to_date with day zero' => ["mysql_str_to_date('2024-01-00', '%Y-%m-%d')", null];
        yield 'str_to_date with a minute that does not exist' => ["mysql_str_to_date('10:60', '%H:%i')", null];
        yield 'str_to_date with a second that does not exist' => ["mysql_str_to_date('10:10:60', '%T')", null];
        yield 'str_to_date with an hour that does not exist' => ["mysql_str_to_date('24:10', '%H:%i')", null];
        yield 'lpad with accents' => ["mysql_lpad('a', '4', 'ñü')", 'ñüña'];
        yield 'locate at the end of a text with accents' => ["mysql_locate('ñ', 'ñandúñ', '6')", '6'];
        yield 'locate past the end of a text with accents' => ["mysql_locate('', 'ñandúñ', '8')", '0'];
        yield 'truncate text before a number' => ["mysql_truncate('x12.5', '0')", '0.0'];
        yield 'timestampdiff of text before a date' => ["mysql_timestampdiff('DAY', 'x2024-01-01', '2024-01-02')", null];
        yield 'timestampdiff of a date without a month' => ["mysql_timestampdiff('DAY', '2024-00-01', '2024-01-02')", null];
        yield 'str_to_date with the last minute' => ["mysql_str_to_date('23:59:59', '%T')", '23:59:59'];
        yield 'str_to_date with only an hour' => ["mysql_str_to_date('7', '%H')", '07:00:00'];
        yield 'str_to_date with a sign that means something in a pattern' => ["mysql_str_to_date('2024.01(05)', '%Y.%m(%d)')", '2024-01-05'];
        yield 'str_to_date that is not a pattern' => ["mysql_str_to_date('2024x01x05', '%Y.%m.%d')", null];
        yield 'str_to_date without a day' => ["mysql_str_to_date('2024-01', '%Y-%m')", null];
        yield 'date_format of what is not a date' => ["mysql_date_format('x', '%Y')", null];
        yield 'date_format of a date with microseconds' => ["mysql_date_format('2024-01-05 10:20:30.25', '%f')", '250000'];
        yield 'date_format with text' => ["mysql_date_format('2024-01-05', 'día %e de %M')", 'día 5 de January'];
    }

    #[DataProvider('textFunctionProvider')]
    public function testMysqlFunctions(string $call, ?string $expected): void
    {
        self::assertSame($expected, self::value($call));
    }

    public function testUuid(): void
    {
        $uuid = self::value('mysql_uuid()');

        self::assertMatchesRegularExpression('~^[0-9a-f]{8}-[0-9a-f]{4}-1[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$~D', $uuid);
        self::assertNotSame($uuid, self::value('mysql_uuid()'));

        $pdo = mysql_shim_test_pdo();
        Functions::register($pdo);
        $variants = [];
        for ($i = 0; $i < 200; ++$i) {
            $variants[$pdo->query('SELECT mysql_uuid()')->fetchColumn()[19]] = true;
        }
        ksort($variants, SORT_STRING);
        self::assertSame('89ab', implode('', array_keys($variants)));
    }

    public function testLikeEscape(): void
    {
        self::assertSame('a\\_b\\%c', self::value("like_escape('a|_b|%c', '|')"));
        self::assertSame('100\\|', self::value("like_escape('100||', '|')"));
        self::assertSame('c:\\\\dir\\%', self::value("like_escape('c:\\dir!%', '!')"));
        self::assertSame('%x_', self::value("like_escape('%x_', '|')"));
        self::assertSame('x|', self::value("like_escape('x|', '|')"));
        self::assertSame('', self::value("like_escape('', '|')"));
        self::assertSame('5\\%', self::value("like_escape(5 || '0%', 0)"));
        self::assertNull(self::value("like_escape(NULL, '|')"));
        self::assertNull(self::value("like_escape('a', NULL)"));
    }

    public function testFulltextMatch(): void
    {
        $match = static fn (string $query, string $mode, string ...$columns): float => Functions::fulltextMatch($query, $mode, ...$columns);

        // Natural language: any word, counted, whatever the case; words match from their start.
        self::assertSame(1.0, $match('whales', 'NATURAL', 'First item about Whales'));
        self::assertSame(2.0, $match('WHALE', 'NATURAL', 'whales', 'and a whale'));
        self::assertSame(0.0, $match('hales', 'NATURAL', 'whales'));
        self::assertSame(1.0, $match('ñandú', 'NATURAL', 'Second item about ÑANDÚ birds'));
        self::assertSame(2.0, $match('birds  whales', 'NATURAL', 'whales, birds'));
        self::assertSame(1.0, $match('+birds -whales', 'NATURAL', 'whales'));
        self::assertSame(0.0, $match('', 'NATURAL', 'whales'));
        self::assertSame(0.0, $match('+ - ""', 'BOOLEAN', 'whales'));
        self::assertSame(1.0, $match("o'neil", 'NATURAL', "Mr O'Neil"));
        self::assertSame(1.0, $match('a.b', 'NATURAL', 'x b'));
        // Boolean mode.
        self::assertSame(2.0, $match('+whales birds', 'BOOLEAN', 'whales and birds'));
        self::assertSame(1.0, $match('+whales birds', 'BOOLEAN', 'whales only'));
        self::assertSame(0.0, $match('+whales birds', 'BOOLEAN', 'birds only'));
        self::assertSame(0.0, $match('whales -birds', 'BOOLEAN', 'whales and birds'));
        self::assertSame(1.0, $match('whales -birds', 'BOOLEAN', 'whales'));
        self::assertSame(0.0, $match('-birds', 'BOOLEAN', 'whales'));
        self::assertSame(1.0, $match('wha*', 'BOOLEAN', 'whales'));
        self::assertSame(1.0, $match('"about whales"', 'BOOLEAN', 'item about whales'));
        self::assertSame(0.0, $match('+"whales about"', 'BOOLEAN', 'item about whales'));
        self::assertSame(1.0, $match('"" whales', 'BOOLEAN', 'whales'));
        self::assertSame(1.0, $match('-birds whales', 'BOOLEAN', 'whales'));
        self::assertSame(0.0, $match('"a.b"', 'BOOLEAN', 'axb'));
        self::assertSame(1.0, $match('"a.b"', 'BOOLEAN', 'see a.b here'));
        self::assertSame(1.0, $match('"c++ (x)"', 'BOOLEAN', 'about C++ (X)'));
        // NULL columns are empty; it is reachable from SQL.
        self::assertSame(1.0, Functions::fulltextMatch('a', 'NATURAL', null, 'a'));
        self::assertSame(0.0, Functions::fulltextMatch('a', 'NATURAL', null));
        self::assertSame(2.0, self::value("fulltext_match('item', 'NATURAL', 'An item', NULL, 'item two')"));
    }

    public function testDistinctGroupConcat(): void
    {
        $pdo = mysql_shim_test_pdo();
        Functions::register($pdo);
        $pdo->exec('CREATE TABLE t (g INTEGER, v)');
        $pdo->exec("INSERT INTO t VALUES (1, 'b'), (1, 'a'), (1, 'b'), (1, NULL), (1, 'C'), (2, 10), (2, 9), (2, 10), (3, NULL)");
        $one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();

        self::assertSame('b|a|C', $one("SELECT group_concat_distinct(v, '|') FROM t WHERE g = 1"));
        self::assertSame('b,a,C', $one('SELECT group_concat_distinct(v) FROM t WHERE g = 1'));
        self::assertSame('a, b, C', $one("SELECT group_concat_distinct(v, ', ', 'ASC') FROM t WHERE g = 1"));
        self::assertSame('C, b, a', $one("SELECT group_concat_distinct(v, ', ', 'desc') FROM t WHERE g = 1"));
        self::assertSame('9-10', $one("SELECT group_concat_distinct(v, '-', 'ASC') FROM t WHERE g = 2"));
        self::assertSame('10-9', $one("SELECT group_concat_distinct(v, '-', 'DESC') FROM t WHERE g = 2"));
        self::assertNull($one("SELECT group_concat_distinct(v, '-') FROM t WHERE g = 3"));
        self::assertNull($one("SELECT group_concat_distinct(v, '-') FROM t WHERE g = 4"));
        self::assertSame(
            [[1, 'a/b/C'], [2, '9/10'], [3, null]],
            $pdo->query("SELECT g, group_concat_distinct(v, '/', 'ASC') FROM t GROUP BY g ORDER BY g")->fetchAll(\PDO::FETCH_NUM),
        );
    }

    public function testFunctionsCanBeUsedInIndexes(): void
    {
        $pdo = mysql_shim_test_pdo();
        Functions::register($pdo);
        $pdo->exec('CREATE TABLE t (a TEXT, b INTEGER)');

        // SQLite only accepts deterministic functions in an index.
        $pdo->exec('CREATE INDEX t_a ON t (LOWER(a))');
        $pdo->exec('CREATE INDEX t_u ON t (UPPER(a))');
        $pdo->exec("INSERT INTO t VALUES ('ÁB', 2)");

        self::assertSame('ÁB', $pdo->query("SELECT a FROM t WHERE LOWER(a) = 'áb'")->fetchColumn());
    }

    public function testRound(): void
    {
        foreach ([
            ["'2.675', 2", '2.68'], ["'1.005', 2", '1.01'], ["'-2.5'", '-3'], ["'2.4'", '2'], ["'1234', -2", '1200'], ["'1250', '-2'", '1300'],
            // Longer than what a float keeps.
            ["'9007199254740993', 2", '9007199254740993'], ["' 7 '", '7'], ["'-7'", '-7'], ["'abc'", '0'], ["'1.5', NULL", null], ['NULL, 1', null],
            ["'0.1234567890123456789', 40", '0.12345678901234568'],
        ] as [$arguments, $expected]) {
            self::assertSame($expected, self::value('mysql_round(' . $arguments . ')'), $arguments);
        }
    }

    public function testNumbersAreRoundedAndStringsAreCut(): void
    {
        foreach ([
            '55.5' => '56', '54.4' => '54', '-1.5' => '-2', '7' => '7', '9223372036854775807' => '9223372036854775807',
            "'55.9'" => '55', "' -12abc'" => '-12', "'3.9e5'" => '3', "'abc'" => '0', "''" => '0', 'NULL' => null,
        ] as $value => $expected) {
            self::assertSame($expected, self::value('mysql_signed(quote(' . $value . '))'), (string) $value);
        }
    }

    public function testSubstring(): void
    {
        foreach ([
            "'ñandú', '1'" => 'ñandú', "'ñandú', '2'" => 'andú', "'ñandú', '2', '3'" => 'and', "'ñandú', '-2'" => 'dú', "'ñandú', '-5', '1'" => 'ñ',
            "'ñandú', '5'" => 'ú', "'ñandú', '5', '9'" => 'ú',
            // Outside of the text.
            "'ñandú', '0'" => '', "'ñandú', '6'" => '', "'ñandú', '-6'" => '', "'ñandú', '1', '0'" => '', "'ñandú', '1', '-1'" => '',
            // Rounded.
            "'ñandú', '1.5'" => 'andú', "'ñandú', '1', '1.5'" => 'ña', "'ñandú', '1.4', '1.4'" => 'ñ',
        ] as $arguments => $expected) {
            self::assertSame($expected, self::value('mysql_substring(' . $arguments . ')'), $arguments);
        }
        self::assertNull(self::value("mysql_substring('a', NULL)"));
        self::assertNull(self::value("mysql_substring('a', '1', NULL)"));
    }

    public function testTimeDiff(): void
    {
        foreach ([
            ['10:00:00', '08:30:00', '01:30:00'], ['08:30:00', '10:00:00', '-01:30:00'], ['100:00:01', '0:00', '100:00:01'], ['-1:00:00', '1:00:05', '-02:00:05'],
            ['2024-01-10 00:00:00', '2024-01-01 00:00:00', '216:00:00'], ['2024-01-01 00:00:00', '2024-01-10 00:00:01', '-216:00:01'],
            ['2024-01-01', '2023-12-31 23:59:59', '00:00:01'], ['10:00:00', '10:00:00', '00:00:00'], ['10:00:00.75', '09:00:00', '01:00:00'],
            // The longest there is.
            ['2024-12-31', '2020-01-01', '838:59:59'], ['2020-01-01', '2024-12-31', '-838:59:59'],
            // A time and a date, or neither.
            ['10:00:00', '2024-01-01 00:00:00', null], ['nonsense', '10:00:00', null], ['10:00:00', 'nonsense', null], ['2024-02-30', '2024-02-01', null],
        ] as [$a, $b, $expected]) {
            self::assertSame($expected, self::value("mysql_timediff('$a', '$b')"), "$a, $b");
        }
    }
}
