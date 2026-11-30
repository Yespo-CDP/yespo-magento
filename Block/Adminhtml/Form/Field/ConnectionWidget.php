<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field as BaseField;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Connection widget of the Yespo admin config.
 */
class ConnectionWidget extends BaseField
{
    /**
     * @param Context $context
     * @param Config $config
     * @param WebsiteResolver $websiteResolver
     * @param StoreManagerInterface $storeManager
     * @param DataSyncState $dataSyncState
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly WebsiteResolver $websiteResolver,
        private readonly StoreManagerInterface $storeManager,
        private readonly DataSyncState $dataSyncState,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->config->isConnectedRaw();
    }

    /**
     * @return bool
     */
    public function canDisconnect(): bool
    {
        return $this->_authorization->isAllowed('Yespo_Cdp::config_disconnect');
    }

    /**
     * @return string
     */
    public function getOrganisationName(): string
    {
        return $this->config->getOrganisationNameRaw();
    }

    /**
     * @return bool
     */
    public function isIntegrationEnabled(): bool
    {
        return $this->config->isEnabledRaw();
    }

    /**
     * @return bool
     */
    public function isDisconnectFailed(): bool
    {
        return $this->config->isDisconnectFailedRaw();
    }

    /**
     * @return bool
     */
    public function isInvalidKeyError(): bool
    {
        return $this->config->getDisabledReasonRaw() === Config::DISABLED_REASON_INVALID_KEY;
    }

    /**
     * @return bool
     */
    public function isConnectionFailureError(): bool
    {
        return $this->config->getDisabledReasonRaw() === Config::DISABLED_REASON_CONNECTION_FAILURE;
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
        return $this->config->isDomainRegisteredRaw();
    }

    /**
     * @return bool
     */
    public function isSiteTrackingInstalled(): bool
    {
        return $this->config->isDomainRegisteredRaw() && $this->config->getSiteScriptRaw() !== '';
    }

    /**
     * @return bool
     */
    public function isWebPushRegistered(): bool
    {
        return $this->config->isWebPushDomainRegisteredRaw()
            && $this->config->getWebPushPageScriptRaw() !== ''
            && $this->config->getWebPushSwContentRaw() !== '';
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
            if ($this->websiteResolver->getDomain((int) $website->getId()) === '') {
                continue;
            }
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
        return $this->config->getConnectedWebsiteIdRaw();
    }

    /**
     * @return string
     */
    public function getConnectedWebsiteName(): string
    {
        $websiteId = $this->config->getConnectedWebsiteIdRaw();
        return $websiteId !== null ? $this->websiteResolver->getWebsiteName($websiteId) : '';
    }

    /**
     * @return array{dataSyncEnabled: bool, sectionState: string, contactsRowState: string,
     *     total: int, synchronized: int, successCount: int, failed: int, importComplete: bool,
     *     errorType: string, ordersRowState: string, ordersTotal: int, ordersSynchronized: int,
     *     ordersSuccessCount: int, ordersFailed: int, ordersImportComplete: bool, ordersErrorType: string}
     */
    public function getDataSyncSnapshot(): array
    {
        return $this->dataSyncState->getSnapshot();
    }

    /**
     * @param string $state
     * @return array{class: string, symbol: string}
     */
    public function getDataSyncIconRender(string $state): array
    {
        return match ($state) {
            Config::DATA_SYNC_STATE_SUCCESS => ['class' => 'yespo-row__icon--success', 'symbol' => '&#10003;'],
            Config::DATA_SYNC_STATE_ERROR   => ['class' => 'yespo-row__icon--error', 'symbol' => '!'],
            Config::DATA_SYNC_STATE_LOADING => ['class' => 'yespo-row__icon--loading', 'symbol' => ''],
            default                          => ['class' => 'yespo-hidden', 'symbol' => ''],
        };
    }

    /**
     * @return bool
     */
    public function isDataSyncSectionError(): bool
    {
        $snapshot = $this->getDataSyncSnapshot();
        return $snapshot['dataSyncEnabled'] && $snapshot['sectionState'] === Config::DATA_SYNC_STATE_ERROR;
    }

    /**
     * @return bool
     */
    public function isOrdersRowError(): bool
    {
        $snapshot = $this->getDataSyncSnapshot();
        return $snapshot['dataSyncEnabled'] && $snapshot['ordersRowState'] === Config::DATA_SYNC_STATE_ERROR;
    }

    /**
     * @return bool
     */
    public function isDataSyncSectionSuccess(): bool
    {
        $snapshot = $this->getDataSyncSnapshot();
        return $snapshot['dataSyncEnabled'] && $snapshot['sectionState'] === Config::DATA_SYNC_STATE_SUCCESS;
    }

    /**
     * @return bool
     */
    public function isDataSyncInvalidKeyError(): bool
    {
        $snapshot = $this->getDataSyncSnapshot();
        return $snapshot['errorType'] === Config::CONTACTS_ERROR_TYPE_INVALID_KEY
            || $snapshot['ordersErrorType'] === Config::CONTACTS_ERROR_TYPE_INVALID_KEY;
    }

    /**
     * @return string
     */
    public function getDataSyncErrorText(): string
    {
        if ($this->isDataSyncInvalidKeyError()) {
            return (string) __(
                'Invalid API key. Disable integration and try again using a valid API key with Full '
                . 'access permissions. The configuration will restart, but any data already transferred '
                . 'will not be lost.'
            );
        }
        if ($this->isOrdersRowError()) {
            return (string) __('Unable to load orders. Try again. If the problem persists, contact support.');
        }
        return (string) __(
            'Unable to load contacts and orders. Try again. If the problem persists, contact support.'
        );
    }

    /**
     * @return string
     */
    public function getEnableDataSyncUrl(): string
    {
        return $this->getUrl('yespo/setup/enableDataSync');
    }

    /**
     * @return string
     */
    public function getDisableDataSyncUrl(): string
    {
        return $this->getUrl('yespo/setup/disableDataSync');
    }

    /**
     * @return string
     */
    public function getDataSyncStatusUrl(): string
    {
        return $this->getUrl('yespo/setup/dataSyncStatus');
    }

    /**
     * @return string
     */
    public function getRetryDataSyncUrl(): string
    {
        return $this->getUrl('yespo/setup/retryDataSync');
    }

    /**
     * @param AbstractElement $element
     * @return string
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    protected function _getElementHtml(AbstractElement $element): string
    {
        $this->setTemplate('Yespo_Cdp::system/connection_widget.phtml');
        return $this->_toHtml();
    }
}
