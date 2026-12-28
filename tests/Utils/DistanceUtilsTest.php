<?php

namespace App\Tests\Utils;

use App\Utils\DistanceUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DistanceUtilsTest extends TestCase {

    /**
     * @return iterable<string, float[]>
     */
    public static function distances(): iterable {
        yield 'below the middle' => [ 3.44, 3.4 ];
        yield 'middle' => [ 3.45, 3.5 ];
        yield 'above the middle' => [ 3.46, 3.5 ];
        yield 'rounded only once' => [ 3.449, 3.4 ];
        yield 'one decimal place' => [ 3.4, 3.4 ];
        yield 'unknown' => [ 0.0, 0.0 ];
        yield 'very short' => [ 0.04, 0.1 ];
        yield 'invalid' => [ -0.04, -0.04 ];
    }

    #[DataProvider('distances')]
    public function testRound(float $distance, float $expected): void {
        $this->assertSame($expected, DistanceUtils::round($distance));
    }
}
