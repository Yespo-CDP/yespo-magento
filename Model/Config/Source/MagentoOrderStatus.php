<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Sales\Model\ResourceModel\Order\Status\CollectionFactory as OrderStatusCollectionFactory;

/**
 * Class MagentoOrderStatus
 * @package Yespo\Cdp\Model\Config\Source
 */
class MagentoOrderStatus implements OptionSourceInterface
{
    /**
     * MagentoOrderStatus constructor.
     * @param OrderStatusCollectionFactory $orderStatusCollectionFactory
     */
    public function __construct(
        private readonly OrderStatusCollectionFactory $orderStatusCollectionFactory
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        $collection = $this->orderStatusCollectionFactory->create();
        $collection->setOrder('label', 'ASC');

        $options = [];
        foreach ($collection->toOptionArray() as $option) {
            $value = (string) ($option['value'] ?? '');
            if ($value === '') {
                continue;
            }
            $options[] = ['value' => $value, 'label' => (string) ($option['label'] ?? $value)];
        }
        return $options;
    }
}
