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
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\SessionException;

/**
 * Registers the store domain in Yespo and saves the site tracking script.
 */
class ConnectDomain extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::config_general';

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param WriterInterface $configWriter
     * @param WebsiteResolver $websiteResolver
     * @param MonitoringLogger $monitoringLogger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly WriterInterface $configWriter,
        private readonly WebsiteResolver $websiteResolver,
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

        $websiteId = $this->config->getConnectedWebsiteIdRaw();
        $domain    = $websiteId !== null ? $this->websiteResolver->getDomain($websiteId) : '';
        if ($domain === '') {
            $this->monitoringLogger->logError(
                EventCode::RESOLVE_DOMAIN_FAILED,
                'Resolved domain is empty.',
                $this->monitoringLogger->buildData()
            );
            return $result->setData([
                'success'   => false,
                'error'     => (string) __('Could not resolve store domain.'),
                'retryable' => false,
            ]);
        }

        if ($this->config->isDisconnectFailedRaw()) {
            return $result->setData([
                'success'   => false,
                'error'     => (string) __('Disconnect did not fully complete. Check file/database permissions and try again.'),
                'retryable' => false,
            ]);
        }

        $connectionId = $this->config->getConnectionIdRaw();
        $requestBody  = ['domain' => $domain];

        if (!$this->config->isDomainRegisteredRaw() || $this->config->getSiteIdRaw() === '') {
            try {
                $registerResult = $this->apiClient->registerSiteDomain($domain);
                $siteId         = (string) ($registerResult['siteId'] ?? '');
                if ($siteId === '') {
                    $siteId = $this->lookUpSiteId($domain);
                }
                if ($siteId === '') {
                    throw new ApiException('Yespo did not return a siteId for the domain.', true, 0);
                }
                if (!$this->isSameConnection($websiteId, $connectionId)) {
                    return $result->setData($this->disconnectedResponse());
                }
                $this->configWriter->save('yespo_cdp/integration/site_id', $siteId, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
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

        if (!$this->isSameConnection($websiteId, $connectionId)) {
            return $result->setData($this->disconnectedResponse());
        }

        try {
            $this->configWriter->save('yespo_cdp/integration/site_script', $script, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
                $this->monitoringLogger->logInfo(
                EventCode::INSERT_SITE_SCRIPT_SUCCESS,
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
        } catch (\Throwable $e) {
            $this->monitoringLogger->logError(
                EventCode::INSERT_SITE_SCRIPT_FAILED,
                ThrowableFormatter::describeForRemote($e),
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
            return $result->setData(['success' => false, 'error' => (string) __('Failed to save site script.')]);
        }

        $this->_session->start();
        $this->messageManager->addWarningMessage(
            (string) __('Please flush the cache (System > Cache Management > Flush Magento Cache) so the storefront shows the Yespo script.')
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
     * @phpstan-impure
     * @param int|null $websiteId
     * @param string $connectionId
     * @return bool
     */
    private function isSameConnection(?int $websiteId, string $connectionId): bool
    {
        return $websiteId !== null
            && $this->config->getConnectedWebsiteIdRaw() === $websiteId
            && $this->config->getConnectionIdRaw() === $connectionId
            && !$this->config->isDisconnectFailedRaw();
    }

    /**
     * @return array{success: bool, error: string, retryable: bool}
     */
    private function disconnectedResponse(): array
    {
        $this->monitoringLogger->logError(
            EventCode::INSERT_SITE_SCRIPT_FAILED,
            'The integration was disconnected while the site script was being installed; nothing was saved.',
            $this->monitoringLogger->buildData()
        );

        return ['success' => false, 'error' => (string) __('Site script installation failed.'), 'retryable' => false];
    }

    /**
     * @param string $domain
     * @return string
     */
    private function lookUpSiteId(string $domain): string
    {
        try {
            foreach ($this->apiClient->getDomains() as $row) {
                if ((string) ($row['domain'] ?? '') === $domain && (string) ($row['siteId'] ?? '') !== '') {
                    return (string) $row['siteId'];
                }
            }
        } catch (ApiException) {
            return '';
        }

        return '';
    }

    /**
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }
}
