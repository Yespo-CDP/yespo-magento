<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Pricing;

use Yespo\Cdp\Model\Pricing\LineAmounts;
use PHPUnit\Framework\TestCase;

class LineAmountsTest extends TestCase
{
    /**
     * @return void
     */
    public function testWithoutTaxDisplayTheLineIsPricedNet(): void
    {
        $this->assertEquals(['gross' => 225.0, 'net' => 202.5], LineAmounts::shown(225.0, -22.5, 20.25, 247.5, false));
    }

    /**
     * Tax is calculated on the discounted price, so the discount grows with it.
     *
     * @return void
     */
    public function testTaxIsCountedAfterTheDiscount(): void
    {
        $amounts = LineAmounts::shown(225.0, 22.5, 20.25, 247.5, true);

        $this->assertEqualsWithDelta(247.5, $amounts['gross'], 0.001);
        $this->assertEqualsWithDelta(222.75, $amounts['net'], 0.001);
    }

    /**
     * @return void
     */
    public function testHiddenTaxCompensationIsPartOfTheTax(): void
    {
        $amounts = LineAmounts::shown(225.0, 24.75, 22.5, 247.5, true);

        $this->assertEqualsWithDelta(222.75, $amounts['net'], 0.001);
    }

    /**
     * @return void
     */
    public function testShopWithoutTaxIsLeftAsItWas(): void
    {
        $this->assertEquals(['gross' => 100.0, 'net' => 90.0], LineAmounts::shown(100.0, 10.0, 0.0, 0.0, true));
        $this->assertEquals(['gross' => 100.0, 'net' => 90.0], LineAmounts::shown(100.0, 10.0, 0.0, 100.0, true));
    }

    /**
     * @return void
     */
    public function testGrossIsRebuiltWhenTheInclusiveRowTotalIsMissing(): void
    {
        $amounts = LineAmounts::shown(100.0, 0.0, 20.0, 0.0, true);

        $this->assertEquals(['gross' => 120.0, 'net' => 120.0], $amounts);
    }

    /**
     * @return void
     */
    public function testNetNeverGoesBelowZero(): void
    {
        $this->assertEquals(0.0, LineAmounts::shown(10.0, 50.0, 0.0, 0.0, true)['net']);
    }
}
