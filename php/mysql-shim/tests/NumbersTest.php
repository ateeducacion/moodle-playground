<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Numbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NumbersTest extends TestCase
{
    /** @return iterable<string, array{float, string, string}> */
    public static function numberProvider(): iterable
    {
        yield 'sum' => [0.1 + 0.2, '0.30000000000000004', '0.3'];
        yield 'seventeen digits' => [1234567890.1234567, '1234567890.1234567', '1234567890.12346'];
        yield 'third' => [1 / 3, '0.3333333333333333', '0.333333333333333'];
        yield 'whole' => [100.0, '100', '100'];
        yield 'zero' => [0.0, '0', '0'];
        yield 'negative zero' => [-0.0, '0', '0'];
        yield 'negative' => [-2.5, '-2.5', '-2.5'];
        yield 'less than one' => [0.05, '0.05', '0.05'];
        yield 'small' => [0.00001, '0.00001', '0.00001'];
        yield 'small and negative' => [-2.5e-7, '-0.00000025', '-0.00000025'];
        yield 'smallest that is written whole' => [1.5e-30, '0.0000000000000000000000000000015', '0.0000000000000000000000000000015'];
        yield 'large' => [1e20, '100000000000000000000', '100000000000000000000'];
        // Rounding a whole number would change it.
        yield 'whole number of sixteen digits' => [1234567890123456.0, '1234567890123456', '1234567890123456'];
        yield 'huge' => [1e300, '1.0E+300', '1.0E+300'];
        yield 'infinite' => [INF, 'INF', 'INF'];
    }

    #[DataProvider('numberProvider')]
    public function testText(float $number, string $exact, string $rounded): void
    {
        $precision = [ini_get('precision'), ini_get('serialize_precision')];
        try {
            // Moodle sets the first one.
            ini_set('precision', '14');
            self::assertSame($exact, Numbers::text($number));
            self::assertSame($rounded, Numbers::text($number, false));
        } finally {
            ini_set('precision', $precision[0]);
            ini_set('serialize_precision', $precision[1]);
        }
    }
}
