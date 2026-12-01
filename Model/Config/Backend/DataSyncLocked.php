<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Backend;

use Yespo\Cdp\Model\Config as YespoConfig;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value as BaseValue;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * Keeps a setting unchanged once the historical import has started.
 */
class DataSyncLocked extends BaseValue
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
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly YespoConfig $yespoConfig,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * @return $this
     */
    public function beforeSave(): static
    {
        if ($this->yespoConfig->isDataSyncLockedRaw()) {
            $this->setValue($this->getOldValue());
            return $this;
        }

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
