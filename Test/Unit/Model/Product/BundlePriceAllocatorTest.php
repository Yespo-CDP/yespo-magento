<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Product;

use Yespo\Cdp\Model\Product\BundlePriceAllocator;
use PHPUnit\Framework\TestCase;

class BundlePriceAllocatorTest extends TestCase
{
    private BundlePriceAllocator $allocator;
    private int $seed = 1;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->allocator = new BundlePriceAllocator();
    }

    /**
     * @param array{units: list<int>, residual: int} $result
     * @param list<array{qty: float, own: int, weight: int}> $lines
     * @return int
     */
    private function placed(array $result, array $lines): int
    {
        $sum = 0;
        foreach ($lines as $index => $line) {
            $sum += $result['units'][$index] * (int) round($line['qty']);
        }
        return $sum;
    }

    /**
     * @return void
     */
    public function testNoComponentsAllocatesNothing(): void
    {
        $this->assertSame(['units' => [], 'residual' => 0], $this->allocator->allocate(1000, [], true));
    }

    /**
     * @return void
     */
    public function testFixedPriceIsSpreadInProportionToTheWeights(): void
    {
        $lines = [
            ['qty' => 1.0, 'own' => 0, 'weight' => 7000],
            ['qty' => 1.0, 'own' => 0, 'weight' => 3000],
            ['qty' => 1.0, 'own' => 0, 'weight' => 2000],
        ];

        $result = $this->allocator->allocate(6000, $lines, true);

        $this->assertSame([3500, 1500, 1000], $result['units']);
        $this->assertSame(0, $result['residual']);
    }

    /**
     * @return void
     */
    public function testAnIndivisibleTotalGoesToOneUnitPriceSoTheLinesAddUpExactly(): void
    {
        $lines = [
            ['qty' => 1.0, 'own' => 0, 'weight' => 100],
            ['qty' => 1.0, 'own' => 0, 'weight' => 100],
            ['qty' => 1.0, 'own' => 0, 'weight' => 100],
        ];

        $result = $this->allocator->allocate(10000, $lines, true);

        $this->assertSame(10000, $this->placed($result, $lines));
        $this->assertSame(0, $result['residual']);
    }

    /**
     * @return void
     */
    public function testEqualSharesWhenEveryWeightIsZero(): void
    {
        $lines = [
            ['qty' => 1.0, 'own' => 0, 'weight' => 0],
            ['qty' => 1.0, 'own' => 0, 'weight' => 0],
        ];

        $this->assertSame([500, 500], $this->allocator->allocate(1000, $lines, true)['units']);
    }

    /**
     * @return void
     */
    public function testDynamicBundleKeepsTheComponentsOwnNetPrices(): void
    {
        $lines = [['qty' => 1.0, 'own' => 42750, 'weight' => 0]];

        $result = $this->allocator->allocate(42750, $lines, false);

        $this->assertSame([42750], $result['units']);
        $this->assertSame(0, $result['residual']);
    }

    /**
     * @return void
     */
    public function testDynamicBundleAbsorbsTheDifferenceToTheTargetOnItsLargestComponent(): void
    {
        $lines = [
            ['qty' => 1.0, 'own' => 3000, 'weight' => 0],
            ['qty' => 1.0, 'own' => 12000, 'weight' => 0],
        ];

        $result = $this->allocator->allocate(14500, $lines, false);

        $this->assertSame([3000, 11500], $result['units']);
    }

    /**
     * @return void
     */
    public function testLeftoverGoesToAComponentWhoseQuantityDividesIt(): void
    {
        $lines = [
            ['qty' => 3.0, 'own' => 0, 'weight' => 1],
            ['qty' => 1.0, 'own' => 0, 'weight' => 1],
        ];

        $result = $this->allocator->allocate(1000, $lines, true);

        $this->assertSame(1000, $this->placed($result, $lines));
        $this->assertSame(0, $result['residual']);
    }

    /**
     * @return void
     */
    public function testReportsTheResidualWhenNoQuantityDividesTheLeftover(): void
    {
        $lines = [
            ['qty' => 3.0, 'own' => 0, 'weight' => 1],
            ['qty' => 3.0, 'own' => 0, 'weight' => 1],
        ];

        $result = $this->allocator->allocate(1000, $lines, true);

        $this->assertSame(1000, $this->placed($result, $lines) + $result['residual']);
        $this->assertGreaterThan(0, $result['residual']);
        $this->assertLessThan(3, $result['residual']);
    }

    /**
     * @return void
     */
    public function testAComponentBoughtOnceAlwaysAbsorbsTheLeftoverExactly(): void
    {
        $this->seed = 20260929;
        for ($case = 0; $case < 300; $case++) {
            $lines = [['qty' => 1.0, 'own' => 0, 'weight' => $this->nextInt(1, 20000)]];
            for ($n = $this->nextInt(1, 4); $n > 0; $n--) {
                $lines[] = ['qty' => (float) $this->nextInt(1, 6), 'own' => 0, 'weight' => $this->nextInt(0, 20000)];
            }
            $target = $this->nextInt(0, 900000);

            $result = $this->allocator->allocate($target, $lines, true);

            $this->assertSame(0, $result['residual'], "case $case");
            $this->assertSame($target, $this->placed($result, $lines), "case $case");
        }
    }

    /**
     * @param int $min
     * @param int $max
     * @return int
     */
    private function nextInt(int $min, int $max): int
    {
        $this->seed = ($this->seed * 1103515245 + 12345) & 0x7fffffff;

        return $min + ($this->seed >> 8) % ($max - $min + 1);
    }
}
