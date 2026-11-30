<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The browser cookie that ties a visitor to a Yespo contact.
 */
class ScCookieReaderTest extends TestCase
{
    private CookieManagerInterface&MockObject $cookieManager;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->cookieManager = $this->createMock(CookieManagerInterface::class);
    }

    /**
     * @return void
     */
    public function testReadsTheScCookie(): void
    {
        $this->cookieManager->expects($this->once())->method('getCookie')->with('sc', '')->willReturn('browser-sc');

        $this->assertSame('browser-sc', (new ScCookieReader($this->cookieManager))->read());
    }

    /**
     * @return void
     */
    public function testAnAbsentCookieIsAnEmptyString(): void
    {
        $this->cookieManager->method('getCookie')->willReturn(null);

        $this->assertSame('', (new ScCookieReader($this->cookieManager))->read());
    }
}
