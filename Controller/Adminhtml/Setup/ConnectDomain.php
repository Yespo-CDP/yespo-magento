<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Class ConnectDomain
 * @package Yespo\Cdp\Controller\Adminhtml\Setup
 */
class ConnectDomain extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::config_general';

    /**
     * ConnectDomain constructor.
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param ApiClient $apiClient
     * @param Config $config
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param WebsiteResolver $websiteResolver
     * @param MonitoringLogger $monitoringLogger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly ApiClient $apiClient,
        private readonly Config $config,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly WebsiteResolver $websiteResolver,
        private readonly MonitoringLogger $monitoringLogger
    ) {
        parent::__construct($context);
    }

    /**
     * @return Json
     * @throws \Magento\Framework\Exception\SessionException
     */
    public function execute(): Json
    {
        $this->_session->writeClose();

        $result = $this->resultJsonFactory->create();

        $websiteId = $this->config->getConnectedWebsiteId();
        $domain    = $websiteId !== null ? $this->websiteResolver->getDomain($websiteId) : '';
        if ($domain === '') {
            $this->monitoringLogger->logError(
                EventCode::RESOLVE_DOMAIN_FAILED,
                'Resolved domain is empty.',
                $this->monitoringLogger->buildData()
            );
            return $result->setData(['success' => false, 'error' => (string) __('Could not resolve store domain.')]);
        }

        $requestBody = ['domain' => $domain];

        if (!$this->config->isDomainRegistered()) {
            try {
                $registerResult = $this->apiClient->registerSiteDomain($domain);
                $siteId         = (string) ($registerResult['siteId'] ?? '');
                if ($siteId !== '') {
                    $this->configWriter->save('yespo_cdp/integration/site_id', $siteId, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
                }
                $this->configWriter->save('yespo_cdp/integration/domain_registered', '1', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
                $this->monitoringLogger->logInfo(
                    EventCode::ADD_DOMAIN_SUCCESS,
                    $this->monitoringLogger->buildData([
                        'domain'       => $domain,
                        'requestBody'  => $requestBody,
                        'responseBody' => $registerResult,
                        'statusCode'   => $this->apiClient->getLastStatusText(),
                    ])
                );
            } catch (ApiException $e) {
                $this->monitoringLogger->logError(
                    EventCode::ADD_DOMAIN_FAILED,
                    $e->getMessage(),
                    $this->monitoringLogger->buildData([
                        'domain'       => $domain,
                        'requestBody'  => $requestBody,
                        'responseBody' => $this->apiClient->getLastResponseBodyDecoded(),
                        'statusCode'   => $this->apiClient->getLastStatusText(),
                    ])
                );
                return $result->setData($this->buildFailureResponse($e, 'Site script installation failed.'));
            }
        }

        try {
            $script = $this->apiClient->getSiteScript();
        } catch (ApiException $e) {
            $this->monitoringLogger->logError(
                EventCode::GET_SCRIPT_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData([
                    'domain'       => $domain,
                    'responseBody' => new \stdClass(),
                    'statusCode'   => $this->apiClient->getLastStatusText(),
                ])
            );
            return $result->setData($this->buildFailureResponse($e, 'Site script installation failed.'));
        }

        if (trim($script) === '') {
            $this->monitoringLogger->logError(
                EventCode::GET_SCRIPT_FAILED,
                'Site script response is empty.',
                $this->monitoringLogger->buildData([
                    'domain'       => $domain,
                    'responseBody' => new \stdClass(),
                    'statusCode'   => $this->apiClient->getLastStatusText(),
                ])
            );
            return $result->setData(['success' => false, 'error' => (string) __('Site script installation failed.')]);
        }

        $this->monitoringLogger->logInfo(
            EventCode::GET_SCRIPT_SUCCESS,
            $this->monitoringLogger->buildData([
                'domain'       => $domain,
                'responseBody' => new \stdClass(),
                'statusCode'   => $this->apiClient->getLastStatusText(),
            ])
        );

        try {
            $this->configWriter->save('yespo_cdp/integration/site_script', $script, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            $this->cacheTypeList->cleanType('config');
            $this->monitoringLogger->logInfo(
                EventCode::INSERT_SITE_SCRIPT_SUCCESS,
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
        } catch (\Throwable $e) {
            $this->monitoringLogger->logError(
                EventCode::INSERT_SITE_SCRIPT_FAILED,
                ThrowableFormatter::describe($e),
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
            return $result->setData(['success' => false, 'error' => (string) __('Failed to save site script.')]);
        }

        $this->_session->start();
        $this->messageManager->addWarningMessage(
            (string) __('Please flush the cache (System > Cache Management > Flush Magento Cache, or at least Full Page Cache) so previously cached storefront pages reflect this change.')
        );

        return $result->setData(['success' => true, 'domain' => $domain]);
    }

    /**
     * @param ApiException $e
     * @param string $genericError
     * @return array{success: bool, error: string, retryable: bool, invalidKey?: bool}
     */
    private function buildFailureResponse(ApiException $e, string $genericError): array
    {
        if ($e->getCode() === 401) {
            return [
                'success'    => false,
                'error'      => (string) __(
                    'Invalid API key. Disable integration and try again using a valid API key with Full access permissions. The configuration will restart, but any data already transferred will not be lost.'
                ),
                'retryable'  => false,
                'invalidKey' => true,
            ];
        }

        return [
            'success'   => false,
            'error'     => (string) __($genericError),
            'retryable' => $e->isRetryable(),
        ];
    }

    /**
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }
}
