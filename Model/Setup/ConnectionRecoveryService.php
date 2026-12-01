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

/**
 * Re-enables the integration once Yespo answers again after a connection-failure pause.
 */
class ConnectionRecoveryService
{
    /**
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param StateWriter $stateWriter
     * @param PauseCatchUp $pauseCatchUp
     * @param Logger $logger
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly StateWriter $stateWriter,
        private readonly PauseCatchUp $pauseCatchUp,
        private readonly Logger $logger
    ) {
    }

    /**
     * @return void
     */
    public function recover(): void
    {
        if ($this->config->getApiKey() === ''
            || $this->config->isEnabledRaw()
            || $this->config->getDisabledReasonRaw() !== Config::DISABLED_REASON_CONNECTION_FAILURE
        ) {
            return;
        }

        try {
            $this->apiClient->getAccountInfo();
        } catch (\Throwable) {
            return;
        }

        $since = $this->config->getConnectionFailureSinceRaw();

        $this->stateWriter->save('yespo_cdp/integration/enabled', '1');
        $this->stateWriter->delete('yespo_cdp/integration/disabled_reason');
        $this->stateWriter->delete('yespo_cdp_options/advanced/connection_failure_count');
        $this->stateWriter->delete('yespo_cdp_options/advanced/connection_failure_since');
        $this->stateWriter->cleanConfigCache();

        $this->logger->info('Yespo CDP: Yespo answers again -- integration re-enabled after the connection-failure pause.');

        try {
            $queued = $this->pauseCatchUp->queue($since);
            $this->logger->info(sprintf(
                'Yespo CDP: queued %d customer(s) and %d order(s) changed during the pause.',
                $queued['customers'],
                $queued['orders']
            ));
        } catch (\Throwable $e) {
            $this->logger->error('Yespo CDP: catching up after the pause failed: ' . ThrowableFormatter::describe($e));
        }
    }
}
