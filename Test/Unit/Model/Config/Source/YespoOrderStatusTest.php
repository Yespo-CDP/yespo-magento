<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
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
    public function testToOptionArrayListsTheFourOfferedStatuses(): void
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
            ],
            $values
        );
        $this->assertSame(
            ['Initialized', 'In progress', 'Delivered', 'Cancelled'],
            $labels
        );
    }
}
