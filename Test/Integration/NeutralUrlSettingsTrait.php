<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration;

use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * URL settings for tests that dispatch a full HTTP request.
 */
trait NeutralUrlSettingsTrait
{
    /**
     * @param ObjectManagerInterface $objectManager
     * @return void
     */
    private function neutralizeDevStoreUrls(ObjectManagerInterface $objectManager): void
    {
        $resource = $objectManager->get(ResourceConnection::class);
        foreach ([
            'admin/url/use_custom_path' => '0',
            'web/unsecure/base_url'     => 'http://localhost/',
            'web/secure/base_url'       => 'http://localhost/',
        ] as $path => $value) {
            $resource->getConnection()->insertOnDuplicate(
                $resource->getTableName('core_config_data'),
                ['scope' => 'default', 'scope_id' => 0, 'path' => $path, 'value' => $value],
                ['value']
            );
        }
        $objectManager->get(ReinitableConfigInterface::class)->reinit();

        foreach (['web/url/use_store' => '0', 'web/url/redirect_to_base' => '0'] as $path => $value) {
            $this->setScopedConfig($objectManager, $path, $value);
        }
    }

    /**
     * @param ObjectManagerInterface $objectManager
     * @param string $path
     * @param string $value
     * @return void
     */
    private function setScopedConfig(ObjectManagerInterface $objectManager, string $path, string $value): void
    {
        $config = $objectManager->get(MutableScopeConfigInterface::class);
        $config->setValue($path, $value, 'default');

        $storeManager = $objectManager->get(StoreManagerInterface::class);
        foreach ($storeManager->getWebsites() as $website) {
            $config->setValue($path, $value, 'websites', $website->getCode());
        }
        foreach ($storeManager->getStores() as $store) {
            $config->setValue($path, $value, 'stores', $store->getCode());
        }
    }
}
