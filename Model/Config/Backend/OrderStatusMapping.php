<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Backend;

use Yespo\Cdp\Model\Config as YespoConfig;
use Magento\Config\Model\Config\Backend\Serialized\ArraySerialized;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Saves the order status mapping rows.
 */
class OrderStatusMapping extends ArraySerialized
{
    /**
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param YespoConfig $yespoConfig
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array<string, mixed> $data
     * @param Json|null $serializer
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly YespoConfig $yespoConfig,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = [],
        ?Json $serializer = null
    ) {
        parent::__construct(
            $context,
            $registry,
            $config,
            $cacheTypeList,
            $resource,
            $resourceCollection,
            $data,
            $serializer
        );
    }

    /**
     * @return $this
     */
    public function beforeSave(): static
    {
        /** @var mixed $submitted */
        $submitted = $this->getValue();
        $rows = [];
        if (is_array($submitted)) {
            foreach ($submitted as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $magento = trim((string) ($row['magento_status'] ?? ''));
                $yespo   = trim((string) ($row['yespo_status'] ?? ''));
                if ($magento !== '' && ($rows[$magento] ?? '') === '') {
                    $rows[$magento] = $yespo;
                }
            }
        }

        if ($this->yespoConfig->isDataSyncLockedRaw()) {
            foreach ($this->yespoConfig->getOrderStatusMapping() as $magento => $yespo) {
                $rows[(string) $magento] = $yespo;
            }
        }

        $value = [];
        foreach ($rows as $magento => $yespo) {
            $value[(string) $magento] = ['magento_status' => (string) $magento, 'yespo_status' => $yespo];
        }
        $this->setData('value', $value);

        return parent::beforeSave();
    }

    /**
     * @return $this
     * @throws \Exception
     */
    public function delete(): static
    {
        if ($this->yespoConfig->isDataSyncLockedRaw()) {
            return $this;
        }

        return parent::delete();
    }
}
