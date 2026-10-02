<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Source;

use Yespo\Cdp\Model\Config;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Phrase;

/**
 * Class YespoOrderStatus
 * @package Yespo\Cdp\Model\Config\Source
 */
class YespoOrderStatus implements OptionSourceInterface
{
    /**
     * @return array<int, array{value: string, label: Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => Config::ORDER_STATUS_INITIALIZED, 'label' => __('Initialized')],
            ['value' => Config::ORDER_STATUS_IN_PROGRESS, 'label' => __('In Progress')],
            ['value' => Config::ORDER_STATUS_DELIVERED, 'label' => __('Delivered')],
            ['value' => Config::ORDER_STATUS_CANCELLED, 'label' => __('Cancelled')],
            ['value' => Config::ORDER_STATUS_ABANDONED_SHOPPING_CART, 'label' => __('Abandoned Shopping Cart')],
        ];
    }
}
