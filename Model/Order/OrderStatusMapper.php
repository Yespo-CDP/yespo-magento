<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

use Yespo\Cdp\Model\Config;

/**
 * Maps a Magento order status to a Yespo status.
 */
class OrderStatusMapper
{
    /**
     * @param Config $config
     */
    public function __construct(
        private readonly Config $config
    ) {
    }

    /**
     * @param string $magentoStatus
     * @return bool
     */
    public function isMapped(string $magentoStatus): bool
    {
        return isset($this->config->getOrderStatusMapping()[$magentoStatus]);
    }

    /**
     * @param string $magentoStatus
     * @return string
     * @throws \LogicException
     */
    public function resolve(string $magentoStatus): string
    {
        $mapping = $this->config->getOrderStatusMapping();
        if (!isset($mapping[$magentoStatus])) {
            throw new \LogicException(sprintf('Order status "%s" is not mapped to a Yespo status.', $magentoStatus));
        }

        return $mapping[$magentoStatus];
    }
}
