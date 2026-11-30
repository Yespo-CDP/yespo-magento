<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Setup;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Contact\DataSyncResumer;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\PendingReplayTrigger;
use Yespo\Cdp\Model\WebsiteResolver;

/**
 * Updates the local site and Web Push domain status from Yespo.
 */
class DomainStatusSyncService
{
    /**
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param StateWriter $stateWriter
     * @param MonitoringLogger $monitoringLogger
     * @param WebsiteResolver $websiteResolver
     * @param Logger $logger
     * @param PendingReplayTrigger $pendingReplayTrigger
     * @param DataSyncResumer $dataSyncResumer
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly StateWriter $stateWriter,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly WebsiteResolver $websiteResolver,
        private readonly Logger $logger,
        private readonly PendingReplayTrigger $pendingReplayTrigger,
        private readonly DataSyncResumer $dataSyncResumer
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

        $recoveringFromInvalidKey = !$this->config->isEnabledRaw()
            && $this->config->getDisabledReasonRaw() === Config::DISABLED_REASON_INVALID_KEY;

        if (!$this->config->isEnabledRaw() && !$recoveringFromInvalidKey) {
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
                    ThrowableFormatter::describeForRemote($e),
                    $this->monitoringLogger->buildData(['domain' => $domain])
                );
            }
            return;
        }

        if ($recoveringFromInvalidKey) {
            $this->clearInvalidKeyState($domain);
        }

        $wasDomainRegistered  = $this->config->isDomainRegisteredRaw();
        $wasWebPushRegistered = $this->config->isWebPushDomainRegisteredRaw();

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
                ThrowableFormatter::describeForRemote($e),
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
        $this->stateWriter->save('yespo_cdp/integration/enabled', '1');
        $this->stateWriter->delete('yespo_cdp/integration/disabled_reason');
        $this->stateWriter->cleanConfigCache();
        $this->pendingReplayTrigger->trigger();
        $this->resumeImport();

        $this->logger->info(
            sprintf('Yespo CDP: API key valid again - integration re-enabled for %s.', $domain)
        );
        $this->monitoringLogger->logInfo(
            EventCode::SYNC_DOMAIN_STATUS_SUCCESS,
            $this->monitoringLogger->buildData(['domain' => $domain, 'recovered' => true])
        );
    }

    /**
     * @return void
     */
    private function resumeImport(): void
    {
        try {
            $row = $this->dataSyncResumer->resumeAfterInvalidKey();
            if ($row !== null) {
                $this->logger->info(sprintf('Yespo CDP: %s import resumed after the API key became valid again.', $row));
            }
        } catch (\Throwable $e) {
            $this->logger->error('Yespo CDP: could not resume the import: ' . ThrowableFormatter::describe($e));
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
     * @param bool $wasRegistered
     * @return bool
     */
    private function syncDomainRegistration(string $domain, bool $wasRegistered): bool
    {
        $found = false;
        foreach ($this->apiClient->getDomains() as $entry) {
            if (strcasecmp((string) ($entry['domain'] ?? ''), $domain) === 0) {
                $found = true;
                break;
            }
        }

        return $this->resolveWithMissTolerance(
            $found,
            $wasRegistered,
            'yespo_cdp/integration/domain_registered',
            'yespo_cdp_options/advanced/domain_registered_miss_count',
            $this->config->getDomainRegisteredMissCountRaw()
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
            if (strcasecmp((string) ($entry['domain'] ?? ''), $domain) === 0) {
                $found = true;
                break;
            }
        }

        return $this->resolveWithMissTolerance(
            $found,
            $wasRegistered,
            'yespo_cdp/integration/webpush_domain_registered',
            'yespo_cdp_options/advanced/webpush_domain_registered_miss_count',
            $this->config->getWebPushDomainRegisteredMissCountRaw(),
            true
        );
    }

    /**
     * @param bool $foundThisCheck
     * @param bool $wasRegistered
     * @param string $flagPath
     * @param string $missCountPath
     * @param int $currentMissCount
     * @param bool $isWebPush
     * @return bool
     */
    private function resolveWithMissTolerance(
        bool $foundThisCheck,
        bool $wasRegistered,
        string $flagPath,
        string $missCountPath,
        int $currentMissCount,
        bool $isWebPush = false
    ): bool {
        if ($foundThisCheck) {
            if ($currentMissCount > 0) {
                $this->stateWriter->delete($missCountPath);
            }
            if (!$wasRegistered) {
                $this->writeFlag($flagPath, true);
            }
            return true;
        }

        $missCount = $currentMissCount + 1;
        if ($missCount < $this->config->getDomainStatusMissThreshold()) {
            $this->stateWriter->save($missCountPath, (string) $missCount);
            return $wasRegistered;
        }

        if ($currentMissCount > 0) {
            $this->stateWriter->delete($missCountPath);
        }
        if ($wasRegistered) {
            $this->writeFlag($flagPath, false);
        }
        // otherwise Try again skips the registration of the missing domain
        if ($isWebPush && $this->config->isWebPushDomainCreatedRaw()) {
            $this->stateWriter->delete('yespo_cdp/integration/webpush_domain_created');
        }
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
            $this->stateWriter->save($path, '1');
        } else {
            $this->stateWriter->delete($path);
        }
        $this->stateWriter->cleanConfigCache();
    }
}
