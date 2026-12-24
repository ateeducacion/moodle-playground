<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Dates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatesTest extends TestCase
{
    /** @return iterable<string, array{string, array{string, string}|false|null}> */
    public static function dateProvider(): iterable
    {
        yield 'date' => ['2024-01-05', ['2024-01-05', '00:00:00']];
        yield 'without zeros' => ['2024-1-5', ['2024-01-05', '00:00:00']];
        yield 'without zeros, with a time' => ['2024-1-5 1:2:3', ['2024-01-05', '01:02:03']];
        yield 'without seconds' => ['2024-01-05 10:20', ['2024-01-05', '10:20:00']];
        yield 'of ISO 8601' => ['2024-01-05T10:20:30', ['2024-01-05', '10:20:30']];
        yield 'fractions' => ['2024-01-05 10:20:30.250', ['2024-01-05', '10:20:30.25']];
        yield 'no fractions' => ['2024-01-05 10:20:30.000', ['2024-01-05', '10:20:30']];
        yield 'digits' => ['20240105', ['2024-01-05', '00:00:00']];
        yield 'digits with a time' => ['20240105235959', ['2024-01-05', '23:59:59']];
        yield 'leap day' => ['2024-02-29', ['2024-02-29', '00:00:00']];
        yield 'last moment' => ['2024-12-31 23:59:59', ['2024-12-31', '23:59:59']];
        yield 'first year' => ['0000-01-01', ['0000-01-01', '00:00:00']];

        yield 'day that does not exist' => ['2024-02-30', false];
        yield 'leap day of another year' => ['2023-02-29', false];
        yield 'month that does not exist' => ['2024-13-01', false];
        yield 'digits that do not exist' => ['20240230', false];
        yield 'hour that does not exist' => ['2024-01-01 24:00:00', false];
        yield 'minute that does not exist' => ['2024-01-01 23:60:00', false];
        yield 'second that does not exist' => ['2024-01-01 23:59:60', false];

        // The SQL mode decides.
        yield 'zero' => ['0000-00-00', null];
        yield 'zero day' => ['2024-01-00', null];
        yield 'zero month' => ['2024-00-01', null];
        yield 'nothing' => ['', null];
        yield 'text' => ['nonsense', null];
        yield 'text after' => ['2024-01-05 x', null];
        yield 'text before' => ['x2024-01-05', null];
        yield 'line after' => ["2024-01-05\n", null];
        yield 'number' => ['2024010', null];
        yield 'time zone' => ['2024-01-05T10:20:30Z', null];
    }

    /** @param array{string, string}|false|null $expected */
    #[DataProvider('dateProvider')]
    public function testRead(string $text, array|false|null $expected): void
    {
        self::assertSame(is_array($expected) ? array_combine(['date', 'time'], $expected) : $expected, Dates::read($text));
    }

    public function testWhatAColumnStores(): void
    {
        self::assertSame('2024-01-05', Dates::toStore('date', '2024-1-5 10:20:30'));
        self::assertSame('2024-01-05 00:00:00', Dates::toStore('datetime', '2024-1-5'));
        self::assertSame('2024-01-05 10:20:30', Dates::toStore('timestamp', '20240105102030'));
        self::assertSame('2024-01-05 10:20:30', Dates::toStore('datetime', '2024-01-05 10:20:30.75'));
        self::assertNull(Dates::toStore('varchar', '2024-1-5'));
        self::assertFalse(Dates::toStore('date', '2024-02-30'));
        self::assertNull(Dates::toStore('date', 'nonsense'));
    }

    public function testWhatAColumnIsComparedWith(): void
    {
        self::assertSame('2024-01-05', Dates::toCompare('date', '2024-1-5'));
        self::assertSame('2024-01-05', Dates::toCompare('date', '2024-01-05 00:00:00'));
        // Later than the day itself.
        self::assertSame('2024-01-05 10:20:30', Dates::toCompare('date', '2024-01-05 10:20:30'));
        self::assertSame('2024-01-05 00:00:00', Dates::toCompare('datetime', '2024-01-05'));
        self::assertSame('2024-01-05 00:00:00.5', Dates::toCompare('timestamp', '2024-01-05 00:00:00.5'));
        self::assertNull(Dates::toCompare('time', '2024-01-05'));
        self::assertNull(Dates::toCompare('date', '2024-02-30'));
        self::assertNull(Dates::toCompare('date', 'nonsense'));
    }

    public function testTheNumberOfADate(): void
    {
        self::assertSame('%Y%m%d', Dates::asNumber('date'));
        self::assertSame('%Y%m%d%H%i%s', Dates::asNumber('datetime'));
        self::assertSame('%Y%m%d%H%i%s', Dates::asNumber('timestamp'));
        self::assertSame('%H%i%s', Dates::asNumber('time'));
        self::assertNull(Dates::asNumber('varchar'));
    }
}
