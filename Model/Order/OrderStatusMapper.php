<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

use Yespo\Cdp\Model\Config;

/**
 * Class OrderStatusMapper
 * @package Yespo\Cdp\Model\Order
 */
class OrderStatusMapper
{
    /**
     * OrderStatusMapper constructor.
     * @param Config $config
     */
    public function __construct(
        private readonly Config $config
    ) {
    }

    /**
     * @param string $magentoStatus
     * @param int|null $storeId
     * @return string
     */
    public function resolve(string $magentoStatus, ?int $storeId = null): string
    {
        $mapping = $this->config->getOrderStatusMapping($storeId);
        return $mapping[$magentoStatus] ?? Config::ORDER_STATUS_INITIALIZED;
    }
}
