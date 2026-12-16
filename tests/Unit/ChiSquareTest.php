<?php

namespace Tests\Unit;

use App\Domain\Surveys\ChiSquare;
use PHPUnit\Framework\TestCase;

class ChiSquareTest extends TestCase
{
    public function test_known_values(): void
    {
        $r = ChiSquare::test(['a' => ['x' => 10, 'y' => 20], 'b' => ['x' => 20, 'y' => 10]]);
        $this->assertEqualsWithDelta(20 / 3, $r['statistic'], 1e-9);
        $this->assertSame(1, $r['degrees_of_freedom']);
        $this->assertEqualsWithDelta(0.009823, $r['p_value'], 1e-6);
        $this->assertEqualsWithDelta(1 / 3, $r['cramers_v'], 1e-9);
        $this->assertTrue($r['reliable']);
    }

    public function test_p_value_matches_closed_form_in_both_branches(): void
    {
        // Con 2 grados de libertad p = e^(-x/2); con 4, e^(-x/2)(1 + x/2).
        foreach ([[[10, 20], [20, 20], [30, 10]], [[11, 10], [10, 10], [10, 11]]] as $matrix) {
            $r = ChiSquare::test($matrix);
            $this->assertEqualsWithDelta(exp(-$r['statistic'] / 2), $r['p_value'], 1e-9);
        }
        foreach ([[[9, 1, 2], [1, 9, 1], [2, 1, 9]], [[5, 5, 6], [5, 5, 5], [6, 5, 5]]] as $matrix) {
            $r = ChiSquare::test($matrix);
            $half = $r['statistic'] / 2;
            $this->assertEqualsWithDelta(exp(-$half) * (1 + $half), $r['p_value'], 1e-9);
        }
    }

    public function test_empty_options_and_small_samples(): void
    {
        $r = ChiSquare::test(['a' => ['x' => 1, 'z' => 0], 'b' => ['y' => 1]]);
        $this->assertSame(1, $r['degrees_of_freedom']);
        $this->assertFalse($r['reliable']);
        $this->assertNull(ChiSquare::test(['a' => ['x' => 3, 'y' => 4]]));
        $this->assertNull(ChiSquare::test([]));
    }
}
