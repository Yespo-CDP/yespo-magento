<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Setup;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;

/**
 * Class DomainStatusSyncService
 * @package Yespo\Cdp\Model\Setup
 */
class DomainStatusSyncService
{
    /**
     * DomainStatusSyncService constructor.
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param MonitoringLogger $monitoringLogger
     * @param WebsiteResolver $websiteResolver
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly WebsiteResolver $websiteResolver
    ) {
    }

    /**
     * @return void
     */
    public function sync(): void
    {
        if ($this->config->getApiKey() === '') {
            return;
        }

        if (!$this->config->isEnabled()) {
            return;
        }

        $domain = $this->resolveDomain();
        if ($domain === null) {
            return;
        }

        try {
            $this->apiClient->getAccountInfo();
        } catch (\Throwable $e) {
            $this->monitoringLogger->logError(
                EventCode::SYNC_DOMAIN_STATUS_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
            return;
        }

        $wasDomainRegistered  = $this->config->isDomainRegistered();
        $wasWebPushRegistered = $this->config->isWebPushDomainRegistered();

        try {
            $isDomainRegistered  = $this->syncDomainRegistration($domain);
            $isWebPushRegistered = $this->syncWebPushRegistration($domain);
            $this->cacheTypeList->cleanType('config');

            if ($isDomainRegistered !== $wasDomainRegistered || $isWebPushRegistered !== $wasWebPushRegistered) {
                $this->monitoringLogger->logInfo(
                    EventCode::SYNC_DOMAIN_STATUS_SUCCESS,
                    $this->monitoringLogger->buildData(['domain' => $domain])
                );
            }
        } catch (\Throwable $e) {
            $this->monitoringLogger->logError(
                EventCode::SYNC_DOMAIN_STATUS_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
        }
    }

    /**
     * @return string|null
     */
    private function resolveDomain(): ?string
    {
        $websiteId = $this->config->getConnectedWebsiteId();
        $domain    = $websiteId !== null ? $this->websiteResolver->getDomain($websiteId) : '';

        if ($domain === '') {
            $this->monitoringLogger->logError(
                EventCode::RESOLVE_DOMAIN_FAILED,
                'Resolved domain is empty.',
                $this->monitoringLogger->buildData()
            );
            return null;
        }

        return $domain;
    }

    /**
     * @param string $domain
     * @return bool
     */
    private function syncDomainRegistration(string $domain): bool
    {
        $registered = false;
        foreach ($this->apiClient->getDomains() as $entry) {
            if (($entry['domain'] ?? '') === $domain) {
                $registered = true;
                break;
            }
        }

        $this->writeFlag('yespo_cdp/integration/domain_registered', $registered);

        return $registered;
    }

    /**
     * @param string $domain
     * @return bool
     */
    private function syncWebPushRegistration(string $domain): bool
    {
        $registered = false;
        foreach ($this->apiClient->getWebPushDomains() as $entry) {
            if (($entry['domain'] ?? '') === $domain) {
                $registered = true;
                break;
            }
        }

        $this->writeFlag('yespo_cdp/integration/webpush_domain_registered', $registered);

        return $registered;
    }

    /**
     * @param string $path
     * @param bool $value
     * @return void
     */
    private function writeFlag(string $path, bool $value): void
    {
        if ($value) {
            $this->configWriter->save($path, '1', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            return;
        }

        $this->configWriter->delete($path, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
    }
}
