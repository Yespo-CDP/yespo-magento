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
 * Class AddressType
 * @package Yespo\Cdp\Model\Config\Source
 */
class AddressType implements OptionSourceInterface
{
    /**
     * @return array<int, array{value: string, label: Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => Config::ADDRESS_TYPE_BILLING, 'label' => __('Default Billing Address')],
            ['value' => Config::ADDRESS_TYPE_SHIPPING, 'label' => __('Default Shipping Address')],
        ];
    }
}
