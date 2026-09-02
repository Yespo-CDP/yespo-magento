<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field as BaseField;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Class ConnectionWidget
 * @package Yespo\Cdp\Block\Adminhtml\Form\Field
 */
class ConnectionWidget extends BaseField
{
    /**
     * ConnectionWidget constructor.
     * @param Context $context
     * @param Config $config
     * @param WebsiteResolver $websiteResolver
     * @param StoreManagerInterface $storeManager
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly WebsiteResolver $websiteResolver,
        private readonly StoreManagerInterface $storeManager,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->config->getApiKey() !== '';
    }

    /**
     * @return string
     */
    public function getOrganisationName(): string
    {
        return $this->config->getOrganisationName();
    }

    /**
     * @return bool
     */
    public function isIntegrationEnabled(): bool
    {
        return $this->config->isEnabled();
    }

    /**
     * @return bool
     */
    public function isInvalidKeyError(): bool
    {
        return $this->config->getDisabledReason() === Config::DISABLED_REASON_INVALID_KEY;
    }

    /**
     * @return bool
     */
    public function isConnectionFailureError(): bool
    {
        return $this->config->getDisabledReason() === Config::DISABLED_REASON_CONNECTION_FAILURE;
    }

    /**
     * @return string
     */
    public function getSaveApiKeyUrl(): string
    {
        return $this->getUrl('yespo/setup/saveApiKey');
    }

    /**
     * @return string
     */
    public function getConnectDomainUrl(): string
    {
        return $this->getUrl('yespo/setup/connectDomain');
    }

    /**
     * @return string
     */
    public function getConnectWebPushUrl(): string
    {
        return $this->getUrl('yespo/setup/connectWebPush');
    }

    /**
     * @return string
     */
    public function getDisconnectUrl(): string
    {
        return $this->getUrl('yespo/setup/disconnect');
    }

    /**
     * @return bool
     */
    public function isDomainRegistered(): bool
    {
        return $this->config->isDomainRegistered();
    }

    /**
     * @return bool
     */
    public function isWebPushRegistered(): bool
    {
        return $this->config->isWebPushDomainRegistered();
    }

    /**
     * @return bool
     */
    public function isWebsiteSelectRequired(): bool
    {
        try {
            return count($this->storeManager->getWebsites()) > 1;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getWebsiteOptions(): array
    {
        try {
            $websites = $this->storeManager->getWebsites();
        } catch (\Throwable) {
            return [];
        }

        $options = [];
        foreach ($websites as $website) {
            $options[] = ['value' => (string) $website->getId(), 'label' => (string) $website->getName()];
        }

        return $options;
    }

    /**
     * @return int|null
     */
    public function getSoleWebsiteId(): ?int
    {
        try {
            $websites = $this->storeManager->getWebsites();
        } catch (\Throwable) {
            return null;
        }

        if (count($websites) !== 1) {
            return null;
        }

        $website = reset($websites);
        return (int) $website->getId();
    }

    /**
     * @return int|null
     */
    public function getConnectedWebsiteId(): ?int
    {
        return $this->config->getConnectedWebsiteId();
    }

    /**
     * @return string
     */
    public function getConnectedWebsiteName(): string
    {
        $websiteId = $this->config->getConnectedWebsiteId();
        return $websiteId !== null ? $this->websiteResolver->getWebsiteName($websiteId) : '';
    }

    /**
     * @param AbstractElement $element
     * @return string
     */
    protected function _getElementHtml(AbstractElement $element): string
    {
        $this->setTemplate('Yespo_Cdp::system/connection_widget.phtml');
        return $this->_toHtml();
    }
}
