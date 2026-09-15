<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Setup;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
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
     * @param Logger $logger
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly WebsiteResolver $websiteResolver,
        private readonly Logger $logger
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

        $recoveringFromInvalidKey = !$this->config->isEnabled()
            && $this->config->getDisabledReason() === Config::DISABLED_REASON_INVALID_KEY;

        if (!$this->config->isEnabled() && !$recoveringFromInvalidKey) {
            return;
        }

        $domain = $this->resolveDomain();
        if ($domain === null) {
            return;
        }

        try {
            $this->apiClient->getAccountInfo();
        } catch (\Throwable $e) {
            if (!$recoveringFromInvalidKey) {
                $this->monitoringLogger->logError(
                    EventCode::SYNC_DOMAIN_STATUS_FAILED,
                    ThrowableFormatter::describe($e),
                    $this->monitoringLogger->buildData(['domain' => $domain])
                );
            }
            return;
        }

        if ($recoveringFromInvalidKey) {
            $this->clearInvalidKeyState($domain);
        }

        $wasDomainRegistered  = $this->config->isDomainRegistered();
        $wasWebPushRegistered = $this->config->isWebPushDomainRegistered();

        try {
            $isDomainRegistered  = $this->syncDomainRegistration($domain, $wasDomainRegistered);
            $isWebPushRegistered = $this->syncWebPushRegistration($domain, $wasWebPushRegistered);

            if ($isDomainRegistered !== $wasDomainRegistered || $isWebPushRegistered !== $wasWebPushRegistered) {
                $this->monitoringLogger->logInfo(
                    EventCode::SYNC_DOMAIN_STATUS_SUCCESS,
                    $this->monitoringLogger->buildData(['domain' => $domain])
                );
            }
        } catch (\Throwable $e) {
            $this->monitoringLogger->logError(
                EventCode::SYNC_DOMAIN_STATUS_FAILED,
                ThrowableFormatter::describe($e),
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
        }
    }

    /**
     * @param string $domain
     * @return void
     */
    private function clearInvalidKeyState(string $domain): void
    {
        $this->configWriter->save(
            'yespo_cdp/integration/enabled',
            '1',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->configWriter->delete(
            'yespo_cdp/integration/disabled_reason',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->cacheTypeList->cleanType('config');

        $this->logger->info(
            sprintf('Yespo CDP: API key valid again - integration re-enabled for %s.', $domain)
        );
        $this->monitoringLogger->logInfo(
            EventCode::SYNC_DOMAIN_STATUS_SUCCESS,
            $this->monitoringLogger->buildData(['domain' => $domain, 'recovered' => true])
        );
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
     * @param bool $wasRegistered
     * @return bool
     */
    private function syncDomainRegistration(string $domain, bool $wasRegistered): bool
    {
        $found = false;
        foreach ($this->apiClient->getDomains() as $entry) {
            if (($entry['domain'] ?? '') === $domain) {
                $found = true;
                break;
            }
        }

        return $this->resolveWithMissTolerance(
            $found,
            $wasRegistered,
            'yespo_cdp/integration/domain_registered',
            'yespo_cdp_options/advanced/domain_registered_miss_count',
            $this->config->getDomainRegisteredMissCount()
        );
    }

    /**
     * @param string $domain
     * @param bool $wasRegistered
     * @return bool
     */
    private function syncWebPushRegistration(string $domain, bool $wasRegistered): bool
    {
        $found = false;
        foreach ($this->apiClient->getWebPushDomains() as $entry) {
            if (($entry['domain'] ?? '') === $domain) {
                $found = true;
                break;
            }
        }

        return $this->resolveWithMissTolerance(
            $found,
            $wasRegistered,
            'yespo_cdp/integration/webpush_domain_registered',
            'yespo_cdp_options/advanced/webpush_domain_registered_miss_count',
            $this->config->getWebPushDomainRegisteredMissCount()
        );
    }

    /**
     * @param bool $foundThisCheck
     * @param bool $wasRegistered
     * @param string $flagPath
     * @param string $missCountPath
     * @param int $currentMissCount
     * @return bool
     */
    private function resolveWithMissTolerance(
        bool $foundThisCheck,
        bool $wasRegistered,
        string $flagPath,
        string $missCountPath,
        int $currentMissCount
    ): bool {
        if ($foundThisCheck) {
            if ($currentMissCount > 0) {
                $this->configWriter->delete($missCountPath, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            }
            $this->writeFlag($flagPath, true);
            return true;
        }

        $missCount = $currentMissCount + 1;
        if ($missCount < $this->config->getDomainStatusMissThreshold()) {
            $this->configWriter->save($missCountPath, (string) $missCount, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
            $this->cacheTypeList->cleanType('config');
            return $wasRegistered;
        }

        if ($currentMissCount > 0) {
            $this->configWriter->delete($missCountPath, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
        }
        $this->writeFlag($flagPath, false);
        return false;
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
        } else {
            $this->configWriter->delete($path, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
        }
        $this->cacheTypeList->cleanType('config');
    }
}
