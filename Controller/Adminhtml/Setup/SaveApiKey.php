<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Validates the Yespo API key against the account and saves it encrypted.
 */
class SaveApiKey extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::config_general';

    private const LOCK_NAME = 'yespo_cdp_connect';

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param ReinitableConfigInterface $reinitableConfig
     * @param EncryptorInterface $encryptor
     * @param MonitoringLogger $monitoringLogger
     * @param StoreManagerInterface $storeManager
     * @param LockManagerInterface $lockManager
     * @param WebsiteResolver $websiteResolver
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly ReinitableConfigInterface $reinitableConfig,
        private readonly EncryptorInterface $encryptor,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly StoreManagerInterface $storeManager,
        private readonly LockManagerInterface $lockManager,
        private readonly WebsiteResolver $websiteResolver
    ) {
        parent::__construct($context);
    }

    /**
     * @return Json
     */
    public function execute(): Json
    {
        if (!$this->lockManager->lock(self::LOCK_NAME, 30)) {
            return $this->resultJsonFactory->create()->setData([
                'success'   => false,
                'error'     => (string) __('Unexpected error while saving the API key. Please try again later.'),
                'retryable' => false,
            ]);
        }
        try {
            return $this->connect();
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    /**
     * @return Json
     */
    private function connect(): Json
    {
        $result = $this->resultJsonFactory->create();
        $apiKey = trim((string) $this->getRequest()->getParam('api_key'));

        if ($apiKey === '') {
            $this->monitoringLogger->logError(
                EventCode::ADD_API_KEY_FAILED,
                'API key is required',
                $this->monitoringLogger->buildData()
            );
            return $result->setData([
                'success'   => false,
                'error'     => (string) __('API key is required'),
                'retryable' => false,
            ]);
        }

        if ($this->config->getConnectedWebsiteIdRaw() !== null) {
            $this->monitoringLogger->logError(
                EventCode::ADD_API_KEY_FAILED,
                'Already connected; a new key requires Disconnect first.',
                $this->monitoringLogger->buildData()
            );
            return $result->setData([
                'success'   => false,
                'error'     => (string) __(
                    'Already connected. Select "Disable integration" first to connect a different key or Website.'
                ),
                'retryable' => false,
            ]);
        }

        $websiteId = $this->resolveWebsiteId();
        if ($websiteId === null) {
            $this->monitoringLogger->logError(
                EventCode::ADD_API_KEY_FAILED,
                'Store is required',
                $this->monitoringLogger->buildData()
            );
            return $result->setData([
                'success'   => false,
                'error'     => (string) __('Store is required'),
                'retryable' => false,
            ]);
        }

        try {
            $info = $this->apiClient->validateApiKey($apiKey);

            $orgId   = (string) ($info['orgId'] ?? '');
            $orgName = (string) ($info['organisationName'] ?? '');

            $this->configWriter->save(
                'yespo_cdp/integration/api_key',
                $this->encryptor->encrypt($apiKey),
                ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                0
            );
            $this->configWriter->save('yespo_cdp/integration/org_id', $orgId, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            $this->configWriter->save('yespo_cdp/integration/organisation_name', $orgName, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            $this->configWriter->save('yespo_cdp/integration/enabled', '1', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            $this->configWriter->save(
                'yespo_cdp/integration/connected_website_id',
                (string) $websiteId,
                ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                0
            );
            $this->configWriter->save(
                'yespo_cdp/integration/connection_id',
                bin2hex(random_bytes(8)),
                ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                0
            );
            $this->configWriter->delete('yespo_cdp/integration/disabled_reason', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            $this->configWriter->delete('yespo_cdp_options/advanced/connection_failure_count', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            $this->configWriter->delete('yespo_cdp_options/advanced/connection_failure_since', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            $this->reinitableConfig->reinit();
            $this->cacheTypeList->cleanType('config');

            $this->monitoringLogger->logInfo(
                EventCode::ADD_API_KEY_SUCCESS,
                $this->monitoringLogger->buildData(['websiteId' => $websiteId])
            );

            return $result->setData(['success' => true, 'orgName' => $orgName, 'orgId' => $orgId]);
        } catch (ApiException $e) {
            $this->monitoringLogger->logError(
                EventCode::ADD_API_KEY_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData(['statusCode' => $e->getCode()])
            );

            if ($e->getCode() === 401) {
                return $result->setData([
                    'success'   => false,
                    'error'     => (string) __(
                        'Invalid API key. Try again using a valid API key with Full access permissions.'
                    ),
                    'retryable' => false,
                ]);
            }

            return $result->setData([
                'success'   => false,
                'error'     => (string) __('API key validation failed. Please check the key and try again.'),
                'retryable' => $e->isRetryable(),
            ]);
        } catch (\Throwable $e) {
            $this->rollbackTentativeConnection();
            $this->monitoringLogger->logError(
                EventCode::ADD_API_KEY_FAILED,
                ThrowableFormatter::describeForRemote($e),
                $this->monitoringLogger->buildData()
            );
            return $result->setData([
                'success'   => false,
                'error'     => (string) __('Unexpected error while saving the API key. Please try again later.'),
                'retryable' => false,
            ]);
        }
    }

    /**
     * @return void
     */
    private function rollbackTentativeConnection(): void
    {
        $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT;
        $this->configWriter->delete('yespo_cdp/integration/api_key', $scope, 0);
        $this->configWriter->delete('yespo_cdp/integration/org_id', $scope, 0);
        $this->configWriter->delete('yespo_cdp/integration/organisation_name', $scope, 0);
        $this->configWriter->delete('yespo_cdp/integration/enabled', $scope, 0);
        $this->configWriter->delete('yespo_cdp/integration/connected_website_id', $scope, 0);
        $this->configWriter->delete('yespo_cdp/integration/connection_id', $scope, 0);
        $this->configWriter->delete('yespo_cdp/integration/disabled_reason', $scope, 0);
        $this->configWriter->delete('yespo_cdp_options/advanced/connection_failure_count', $scope, 0);
        $this->configWriter->delete('yespo_cdp_options/advanced/connection_failure_since', $scope, 0);
        $this->reinitableConfig->reinit();
        $this->cacheTypeList->cleanType('config');
    }

    /**
     * @return int|null
     */
    private function resolveWebsiteId(): ?int
    {
        try {
            $websites = $this->storeManager->getWebsites();
        } catch (\Throwable) {
            return null;
        }

        if (count($websites) <= 1) {
            $website   = reset($websites);
            $websiteId = $website !== false ? (int) $website->getId() : null;
        } else {
            $requested = (int) $this->getRequest()->getParam('website_id');
            $websiteId = isset($websites[$requested]) ? $requested : null;
        }

        return $websiteId !== null && $this->websiteResolver->getDomain($websiteId) !== '' ? $websiteId : null;
    }

    /**
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }
}
