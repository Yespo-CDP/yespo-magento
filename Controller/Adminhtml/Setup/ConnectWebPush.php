<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Magento\Framework\Exception\SessionException;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\ServiceWorker\Writer as ServiceWorkerWriter;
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
 * Class ConnectWebPush
 * @package Yespo\Cdp\Controller\Adminhtml\Setup
 */
class ConnectWebPush extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::config_general';

    /**
     * ConnectWebPush constructor.
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param ApiClient $apiClient
     * @param Config $config
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param WebsiteResolver $websiteResolver
     * @param ServiceWorkerWriter $serviceWorkerWriter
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
        private readonly ServiceWorkerWriter $serviceWorkerWriter,
        private readonly MonitoringLogger $monitoringLogger
    ) {
        parent::__construct($context);
    }

    /**
     * @return Json
     * @throws SessionException
     */
    public function execute(): Json
    {
        $this->_session->writeClose();

        $result = $this->resultJsonFactory->create();

        $websiteId = $this->config->getConnectedWebsiteId();
        $domain    = $websiteId !== null ? $this->websiteResolver->getDomain($websiteId) : '';
        if ($websiteId === null || $domain === '') {
            $this->monitoringLogger->logError(
                EventCode::RESOLVE_DOMAIN_FAILED,
                'Resolved domain is empty.',
                $this->monitoringLogger->buildData()
            );
            return $result->setData(['success' => false, 'error' => (string) __('Could not resolve store domain.')]);
        }

        $swFileName = $this->serviceWorkerWriter->fileName($websiteId);

        $requestBody = [
            'domain'             => $domain,
            'serviceWorkerName'  => $swFileName,
            'serviceWorkerPath'  => '/',
            'serviceWorkerScope' => '/',
        ];

        if (!$this->config->isWebPushDomainCreated()) {
            try {
                $response = $this->apiClient->enableWebPushDomain($requestBody);
                $errors = (array) ($response['errors'] ?? []);
                if ($errors !== []) {
                    throw new ApiException((string) ($errors[0]['message'] ?? 'Unknown'), false);
                }
                $this->configWriter->save('yespo_cdp/integration/webpush_domain_created', '1', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
                $this->cacheTypeList->cleanType('config');
                $this->monitoringLogger->logInfo(
                    EventCode::ADD_WEB_PUSH_DOMAIN_SUCCESS,
                    $this->monitoringLogger->buildData([
                        'domain'       => $domain,
                        'requestBody'  => $requestBody,
                        'responseBody' => $response,
                        'statusCode'   => $this->apiClient->getLastStatusText(),
                    ])
                );
            } catch (ApiException $e) {
                $this->monitoringLogger->logError(
                    EventCode::ADD_WEB_PUSH_DOMAIN_FAILED,
                    $e->getMessage(),
                    $this->monitoringLogger->buildData([
                        'domain'       => $domain,
                        'requestBody'  => $requestBody,
                        'responseBody' => $this->apiClient->getLastResponseBodyDecoded(),
                        'statusCode'   => $this->apiClient->getLastStatusText(),
                    ])
                );
                return $result->setData($this->buildFailureResponse($e, 'Web Push domain registration failed.'));
            }
        }

        try {
            $scriptData = $this->apiClient->getWebPushScript($domain);
            $this->monitoringLogger->logInfo(
                EventCode::GET_WEB_PUSH_DOMAIN_SUCCESS,
                $this->monitoringLogger->buildData([
                    'domain'       => $domain,
                    'responseBody' => new \stdClass(),
                    'statusCode'   => $this->apiClient->getLastStatusText(),
                ])
            );
        } catch (ApiException $e) {
            $this->monitoringLogger->logError(
                EventCode::GET_WEB_PUSH_DOMAIN_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData([
                    'domain'       => $domain,
                    'responseBody' => new \stdClass(),
                    'statusCode'   => $this->apiClient->getLastStatusText(),
                ])
            );
            return $result->setData($this->buildFailureResponse($e, 'Web Push domain registration failed.'));
        }

        $swContent  = (string) ($scriptData['serviceWorker'] ?? '');
        $pageScript = (string) ($scriptData['script'] ?? '');

        if ($swContent === '' || $pageScript === '') {
            $this->monitoringLogger->logError(
                EventCode::GET_WEB_PUSH_DOMAIN_FAILED,
                'Web Push script response is missing script or serviceWorker.',
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
            return $result->setData(['success' => false, 'error' => (string) __('Web Push domain registration failed.')]);
        }

        try {
            $this->serviceWorkerWriter->write($websiteId, $swContent);
            $this->monitoringLogger->logInfo(
                EventCode::ADD_SERVICE_WORKER_SUCCESS,
                $this->monitoringLogger->buildData(['domain' => $domain, 'path' => '/' . $swFileName])
            );
        } catch (\Throwable $e) {
            $this->monitoringLogger->logError(
                EventCode::ADD_SERVICE_WORKER_FAILED,
                ThrowableFormatter::describe($e),
                $this->monitoringLogger->buildData(['domain' => $domain, 'path' => '/' . $swFileName])
            );
            return $result->setData(['success' => false, 'error' => (string) __('Failed to write service worker file.')]);
        }

        try {
            $this->configWriter->save('yespo_cdp/integration/webpush_page_script', $pageScript, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            $this->configWriter->save('yespo_cdp/integration/webpush_sw_content', $swContent, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            $this->configWriter->save('yespo_cdp/integration/webpush_domain_registered', '1', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            $this->cacheTypeList->cleanType('config');
            $this->monitoringLogger->logInfo(
                EventCode::INSERT_WEB_PUSH_SCRIPT_SUCCESS,
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
        } catch (\Throwable $e) {
            $this->monitoringLogger->logError(
                EventCode::INSERT_WEB_PUSH_SCRIPT_FAILED,
                ThrowableFormatter::describe($e),
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
            return $result->setData(['success' => false, 'error' => (string) __('Failed to save web push script.')]);
        }

        $this->_session->start();
        $this->messageManager->addWarningMessage(
            (string) __('Please flush the cache (System > Cache Management > Flush Magento Cache, or at least Full Page Cache) so previously cached storefront pages reflect this change.')
        );

        return $result->setData([
            'success' => true,
            'note'    => 'Domain registered. Go to Yespo > Settings > Web Push > Activate to start collecting tokens.',
        ]);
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
