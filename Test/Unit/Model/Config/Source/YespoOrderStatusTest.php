<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Source;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\Source\YespoOrderStatus;
use PHPUnit\Framework\TestCase;

class YespoOrderStatusTest extends TestCase
{
    /**
     * @return void
     */
    public function testToOptionArrayListsTheFiveYespoOrderStatuses(): void
    {
        $options = (new YespoOrderStatus())->toOptionArray();

        $values = array_map(static fn (array $o): string => (string) $o['value'], $options);
        $labels = array_map(static fn (array $o): string => (string) $o['label'], $options);

        $this->assertSame(
            [
                Config::ORDER_STATUS_INITIALIZED,
                Config::ORDER_STATUS_IN_PROGRESS,
                Config::ORDER_STATUS_DELIVERED,
                Config::ORDER_STATUS_CANCELLED,
                Config::ORDER_STATUS_ABANDONED_SHOPPING_CART,
            ],
            $values
        );
        $this->assertSame(
            ['Initialized', 'In Progress', 'Delivered', 'Cancelled', 'Abandoned Shopping Cart'],
            $labels
        );
    }
}
