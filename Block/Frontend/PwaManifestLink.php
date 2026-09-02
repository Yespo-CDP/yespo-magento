<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Frontend;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Class PwaManifestLink
 * @package Yespo\Cdp\Block\Frontend
 */
class PwaManifestLink extends Template
{
    /**
     * PwaManifestLink constructor.
     * @param Context $context
     * @param Config $config
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param StoreManagerInterface $storeManager
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly StoreManagerInterface $storeManager,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return string
     */
    public function getManifestUrl(): string
    {
        try {
            /** @var Store $store */
            $store = $this->storeManager->getStore();
            return $store->getBaseUrl() . 'manifest.json';
        } catch (\Throwable) {
            return '/manifest.json';
        }
    }

    /**
     * @return string
     */
    protected function _toHtml(): string
    {
        if (!$this->config->isPwaManifestEnabled()
            || !$this->websiteScopeValidator->isCurrentStoreAllowed()
        ) {
            return '';
        }
        return parent::_toHtml();
    }
}
