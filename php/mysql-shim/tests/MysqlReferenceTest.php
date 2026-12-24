<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Engine;
use MysqlShim\QueryException;
use MysqlShim\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Compares the engine with what a real server answered: see reference/cases.php.
 */
final class MysqlReferenceTest extends TestCase
{
    /** @return iterable<string, array{bool, string, list<list<string|null>>}> */
    public static function queryProvider(): iterable
    {
        foreach (self::expected()['queries'] as $sql => $rows) {
            yield $sql => [true, $sql, $rows];
            yield 'translated: ' . $sql => [false, $sql, $rows];
        }
    }

    /** @param list<list<string|null>> $expected */
    #[DataProvider('queryProvider')]
    public function testAnswersLikeTheServer(bool $passthrough, string $sql, array $expected): void
    {
        $engine = self::engine($passthrough);
        if (str_contains($sql, ' INTERVAL ') && version_compare((string) $engine->pdo()->getAttribute(\PDO::ATTR_SERVER_VERSION), '3.46', '<')) {
            self::markTestSkipped('The last day of a month needs SQLite 3.46: see month-arithmetic in bin/patch-translator.php.');
        }
        self::assertRows($expected, $engine->query($sql), false);
    }

    /** The writes build on each other, so they run in order on one database. */
    public function testStoresWhatTheServerStores(): void
    {
        $cases = require __DIR__ . '/reference/cases.php';
        $expected = self::expected()['writes'];
        foreach ([true, false] as $passthrough) {
            $engine = self::engine($passthrough);
            foreach ($cases['writes'] as [$write, $read]) {
                $engine->query($write);
                self::assertRows($expected[$write], $engine->query($read), true, $write);
            }
        }
    }

    /** @return iterable<string, array{bool, list<string>, list<string|array{columns: list<string>, rows: list<list<string|null>>}>}> */
    public static function scriptProvider(): iterable
    {
        $expected = json_decode((string) file_get_contents(__DIR__ . '/reference/scripts.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (require __DIR__ . '/reference/scripts.php' as $name => $statements) {
            yield $name => [true, $statements, $expected[$name]];
            yield 'translated: ' . $name => [false, $statements, $expected[$name]];
        }
    }

    /**
     * @param list<string>                                                                      $statements
     * @param list<string|array{columns: list<string>, rows: list<list<string|null>>}> $expected
     */
    #[DataProvider('scriptProvider')]
    public function testRunsLikeTheServer(bool $passthrough, array $statements, array $expected): void
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough]);
        $isOld = version_compare((string) $engine->pdo()->getAttribute(\PDO::ATTR_SERVER_VERSION), '3.46', '<');
        self::assertCount(count($statements), $expected);
        foreach ($statements as $i => $sql) {
            if ($isOld && str_contains($sql, ' INTERVAL ')) {
                continue;
            }
            try {
                $result = $engine->query($sql);
            } catch (QueryException $e) {
                self::assertSame($expected[$i], 'error ' . $e->errno, $sql . "\n" . $e->getMessage());
                continue;
            }
            if (is_string($expected[$i])) {
                self::assertSame($expected[$i], 'done', $sql);
                continue;
            }
            self::assertSame($expected[$i]['columns'], $result->columns, $sql);
            self::assertRows($expected[$i]['rows'], $result, false, $sql);
        }
    }

    /**
     * A decimal comes without the zeros and the rounding that MySQL adds when it shows it,
     * so numbers are compared as numbers.
     *
     * @param list<list<string|null>> $expected
     */
    private static function assertRows(array $expected, Result $result, bool $stored, string $message = ''): void
    {
        $actual = [];
        foreach ($result->rows as $i => $row) {
            foreach ($row as $j => $value) {
                $value = $value === null ? null : (string) $value;
                $wanted = $expected[$i][$j] ?? null;
                if ($wanted !== null && $value !== null && is_numeric($wanted) && is_numeric($value)) {
                    $decimals = strlen((string) strrchr($wanted, '.')) - 1;
                    $seen = $stored || $decimals < 1 ? (float) $value : round((float) $value, $decimals);
                    $value = $seen === (float) $wanted ? $wanted : $value;
                }
                $actual[$i][$j] = $value;
            }
        }
        self::assertSame($expected, $actual, $message);
    }

    private static function engine(bool $passthrough): Engine
    {
        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'passthrough' => $passthrough]);
        foreach ((require __DIR__ . '/reference/cases.php')['setup'] as $sql) {
            $engine->query($sql);
        }

        return $engine;
    }

    /** @return array{queries: array<string, list<list<string|null>>>, writes: array<string, list<list<string|null>>>} */
    private static function expected(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/reference/expected.json'), true, 512, JSON_THROW_ON_ERROR);
    }
}
