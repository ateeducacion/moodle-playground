<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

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
}
