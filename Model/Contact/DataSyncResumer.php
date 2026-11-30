<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Framework\Lock\LockManagerInterface;

/**
 * Restarts a stopped Contacts or Orders import row.
 */
class DataSyncResumer
{
    public const LOCK_NAME = 'yespo_cdp_data_sync';

    private const LOCK_TIMEOUT = 10;

    private const TOPIC_CONTACT_BULK_BATCH = 'yespo.contact.bulk_batch';
    private const TOPIC_ORDER_BULK_BATCH   = 'yespo.order.bulk_batch';

    /**
     * @param Config $config
     * @param DataSyncState $dataSyncState
     * @param Publisher $publisher
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        private readonly Config $config,
        private readonly DataSyncState $dataSyncState,
        private readonly Publisher $publisher,
        private readonly LockManagerInterface $lockManager
    ) {
    }

    /**
     * @param 'contacts'|'orders' $row
     * @return void
     */
    public function resumeRow(string $row): void
    {
        $this->dataSyncState->save([
            'data_sync_state'   => Config::DATA_SYNC_STATE_LOADING,
            $row . '_row_state'  => Config::DATA_SYNC_STATE_LOADING,
            $row . '_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
        ]);
        $runId = $this->dataSyncState->startNewRun();

        if ($row === 'orders') {
            $this->publisher->publish(
                self::TOPIC_ORDER_BULK_BATCH,
                ['batch' => $this->config->getOrdersNextBatch(), 'run_id' => $runId]
            );
            return;
        }
        $this->publisher->publish(
            self::TOPIC_CONTACT_BULK_BATCH,
            ['batch' => $this->config->getContactsNextBatch(), 'run_id' => $runId]
        );
    }

    /**
     * @return 'contacts'|'orders'|null
     */
    public function resumeAfterInvalidKey(): ?string
    {
        if (!$this->lockManager->lock(self::LOCK_NAME, self::LOCK_TIMEOUT)) {
            return null;
        }
        try {
            $row = $this->invalidKeyRow();
            if ($row !== null) {
                $this->resumeRow($row);
            }
            return $row;
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    /**
     * @return 'contacts'|'orders'|null
     */
    private function invalidKeyRow(): ?string
    {
        if (!$this->config->isDataSyncEnabledRaw()) {
            return null;
        }
        if ($this->config->getOrdersErrorTypeRaw() === Config::CONTACTS_ERROR_TYPE_INVALID_KEY) {
            return 'orders';
        }
        if ($this->config->getContactsErrorTypeRaw() === Config::CONTACTS_ERROR_TYPE_INVALID_KEY) {
            return 'contacts';
        }
        return null;
    }
}
