<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Functions;
use PHPUnit\Framework\TestCase;

final class FunctionsTest extends TestCase
{
    private static function value(string $expression): mixed
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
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
            "mysql_compare(CAST($left AS TEXT), typeof($left), $right)"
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
        // NULL is unknown.
        self::assertNull($compare('NULL', "'1'"));
        self::assertNull($compare('1', 'NULL'));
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
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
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
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        Functions::register($pdo);
        $pdo->exec('CREATE TABLE t (a TEXT, b INTEGER)');

        // SQLite only accepts deterministic functions in an index.
        $pdo->exec('CREATE INDEX t_a ON t (LOWER(a))');
        $pdo->exec('CREATE INDEX t_u ON t (UPPER(a))');
        $pdo->exec("INSERT INTO t VALUES ('ÁB', 2)");

        self::assertSame('ÁB', $pdo->query("SELECT a FROM t WHERE LOWER(a) = 'áb'")->fetchColumn());
    }
}
