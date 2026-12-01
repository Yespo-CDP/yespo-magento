<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Adminhtml;

use Yespo\Cdp\Block\Adminhtml\HiddenTabs;
use Yespo\Cdp\Model\Config;
use Magento\Backend\Block\Template\Context;
use PHPUnit\Framework\TestCase;

class HiddenTabsTest extends TestCase
{
    /**
     * @param bool $connected
     * @return HiddenTabs
     */
    private function makeBlock(bool $connected): HiddenTabs
    {
        $config = $this->createMock(Config::class);
        $config->method('isConnectedRaw')->willReturn($connected);
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();

        return new HiddenTabs($context, $config);
    }

    /**
     * @return void
     */
    public function testTabsAreHiddenUntilTheApiKeyIsSaved(): void
    {
        $this->assertTrue($this->makeBlock(false)->isHidden());
        $this->assertFalse($this->makeBlock(true)->isHidden());
    }
}
