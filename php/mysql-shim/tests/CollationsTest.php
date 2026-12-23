<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Collations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CollationsTest extends TestCase
{
    private static function pdo(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        Collations::register($pdo);

        return $pdo;
    }

    /** @return iterable<string, array{string}> */
    public static function binaryProvider(): iterable
    {
        foreach (Collations::BINARY as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('binaryProvider')]
    public function testBinaryCollationsCompareBytes(string $name): void
    {
        $row = self::pdo()->query(
            "SELECT 'a' = 'A' COLLATE $name, 'a' = 'a' COLLATE $name, 'a' < 'b' COLLATE $name, 'B' < 'a' COLLATE $name"
        )->fetch(\PDO::FETCH_NUM);

        self::assertSame([0, 1, 1, 1], $row);
    }

    /** @return iterable<string, array{string}> */
    public static function caseInsensitiveProvider(): iterable
    {
        foreach (Collations::CASE_INSENSITIVE as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('caseInsensitiveProvider')]
    public function testCaseInsensitiveCollationsFoldCaseInEveryScript(string $name): void
    {
        $row = self::pdo()->query(
            "SELECT 'a' = 'A' COLLATE $name, 'ñ' = 'Ñ' COLLATE $name, 'a' = 'b' COLLATE $name,"
            . " 'B' < 'a' COLLATE $name, 'a' < 'B' COLLATE $name, 'a' = 'á' COLLATE $name"
        )->fetch(\PDO::FETCH_NUM);

        self::assertSame([1, 1, 0, 0, 1, 0], $row);
    }

    public function testComparisonIsAThreeWayOrder(): void
    {
        self::assertSame(0, Collations::compareIgnoringCase('Éa', 'éA'));
        self::assertLessThan(0, Collations::compareIgnoringCase('a', 'B'));
        self::assertGreaterThan(0, Collations::compareIgnoringCase('C', 'b'));
    }

    public function testAnUnknownCollationIsStillAnError(): void
    {
        $this->expectException(\PDOException::class);

        self::pdo()->query("SELECT 'a' = 'A' COLLATE klingon_ci");
    }
}
