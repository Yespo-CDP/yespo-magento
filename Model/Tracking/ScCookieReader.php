<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Magento\Framework\Stdlib\CookieManagerInterface;

/**
 * Reads the Yespo cookie that ties a browser to a contact; the one place that touches it.
 *
 * @SuppressWarnings(PHPMD.CookieAndSessionMisuse)
 */
class ScCookieReader
{
    private const COOKIE = 'sc';

    /**
     * @param CookieManagerInterface $cookieManager
     */
    public function __construct(
        private readonly CookieManagerInterface $cookieManager
    ) {
    }

    /**
     * @return string
     */
    public function read(): string
    {
        return (string) $this->cookieManager->getCookie(self::COOKIE, '');
    }
}
