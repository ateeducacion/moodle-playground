<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Engine;
use MysqlShim\Schema;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    public function testStorageComesFromSqliteAndIsRemembered(): void
    {
        $pdo = mysql_shim_test_pdo();
        $pdo->exec('CREATE TABLE "od""d" (Id INTEGER, Name TEXT)');
        $schema = new Schema($pdo, static fn (string $table): array => throw new \LogicException('Not needed.'));

        self::assertSame('INTEGER', $schema->storage('od"d', 'id'));
        self::assertSame('TEXT', $schema->storage('od"d', 'NAME'));
        self::assertNull($schema->storage('od"d', 'nope'));
        self::assertNull($schema->storage('nope', 'id'));

        $pdo->exec('ALTER TABLE "od""d" ADD COLUMN nope REAL');
        self::assertNull($schema->storage('od"d', 'nope'));
        $schema->forget();
        self::assertSame('REAL', $schema->storage('od"d', 'nope'));
    }

    public function testColumnsAreDescribedOnceInTheirOrder(): void
    {
        $asked = [];
        $schema = new Schema(mysql_shim_test_pdo(), static function (string $table) use (&$asked): array {
            $asked[] = $table;

            return $table === 't' ? [['Id', 'BIGINT', '0', 'AUTO_INCREMENT'], ['price', 'decimal', '5', null], ['note', 'text', null, '']] : [];
        });

        $expected = [
            'id' => ['type' => 'bigint', 'scale' => 0, 'extra' => 'auto_increment'],
            'price' => ['type' => 'decimal', 'scale' => 5, 'extra' => ''],
            'note' => ['type' => 'text', 'scale' => 0, 'extra' => ''],
        ];
        self::assertSame($expected, $schema->columns('t'));
        self::assertSame($expected, $schema->columns('t'));
        self::assertSame([], $schema->columns('u'));
        self::assertSame([], $schema->columns('u'));
        self::assertSame(['t', 'u'], $asked);

        $schema->forget();
        $schema->columns('t');
        self::assertSame(['t', 'u', 't'], $asked);
    }

    public function testWhichColumnsAreBinary(): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR]);
        $engine->query('CREATE TABLE t (id INT, a VARCHAR(9), b VARCHAR(9) COLLATE utf8mb4_bin NOT NULL, `C c` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin)');
        $engine->query('CREATE TABLE u (id INT, a VARCHAR(9), b VARCHAR(9) COLLATE utf8mb4_general_ci) COLLATE utf8mb4_bin');
        $schema = new Schema($engine->pdo(), static fn () => null);

        self::assertSame([false, false, true, true], array_map(static fn (string $column): bool => $schema->isBinary('t', $column), ['id', 'a', 'B', 'c c']));
        self::assertSame([false, true, false], array_map(static fn (string $column): bool => $schema->isBinary('U', $column), ['id', 'a', 'b']));
        self::assertFalse($schema->isBinary('nope', 'a'));

        // The table that hides it.
        $engine->query('CREATE TEMPORARY TABLE t (a VARCHAR(9) COLLATE utf8mb4_bin, b VARCHAR(9))');
        self::assertTrue($schema->isBinary('t', 'b'));
        $schema->forget();
        self::assertFalse($schema->isBinary('t', 'b'));
        self::assertTrue($schema->isBinary('t', 'a'));
    }
}
