<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Source;

use Yespo\Cdp\Model\Config;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Phrase;

/**
 * Yespo order statuses for the order status mapping.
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
            ['value' => Config::ORDER_STATUS_IN_PROGRESS, 'label' => __('In progress')],
            ['value' => Config::ORDER_STATUS_DELIVERED, 'label' => __('Delivered')],
            ['value' => Config::ORDER_STATUS_CANCELLED, 'label' => __('Cancelled')],
        ];
    }
}
