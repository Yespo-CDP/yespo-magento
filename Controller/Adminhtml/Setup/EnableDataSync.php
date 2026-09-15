<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;

/**
 * Class EnableDataSync
 * @package Yespo\Cdp\Controller\Adminhtml\Setup
 */
class EnableDataSync extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::config_general';

    private const TOPIC_BULK_BATCH = 'yespo.contact.bulk_batch';
    private const TOPIC_SYNC       = 'yespo.contact.sync';
    private const TOPIC_DELETE     = 'yespo.contact.delete';
    private const LOCK_NAME        = 'yespo_cdp_data_sync';
    private const LOCK_TIMEOUT     = 10;

    /**
     * EnableDataSync constructor.
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param Config $config
     * @param DataSyncState $dataSyncState
     * @param CustomerCollectionFactory $customerCollectionFactory
     * @param Publisher $publisher
     * @param MonitoringLogger $monitoringLogger
     * @param PendingResyncTracker $pendingResyncTracker
     * @param PendingDeleteTracker $pendingDeleteTracker
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly Config $config,
        private readonly DataSyncState $dataSyncState,
        private readonly CustomerCollectionFactory $customerCollectionFactory,
        private readonly Publisher $publisher,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly PendingResyncTracker $pendingResyncTracker,
        private readonly PendingDeleteTracker $pendingDeleteTracker,
        private readonly LockManagerInterface $lockManager
    ) {
        parent::__construct($context);
    }

    /**
     * @return Json
     */
    public function execute(): Json
    {
        $this->_session->writeClose();

        $result = $this->resultJsonFactory->create();

        if ($this->config->getApiKey() === '' || !$this->config->isEnabled()) {
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Connect the integration first.'),
            ]);
        }

        $websiteId = $this->config->getConnectedWebsiteId();
        if ($websiteId === null) {
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Connect the integration first.'),
            ]);
        }

        if ($this->config->isDataSyncEnabled()) {
            return $result->setData(array_merge(['success' => true], $this->dataSyncState->getSnapshot()));
        }

        if (!$this->lockManager->lock(self::LOCK_NAME, self::LOCK_TIMEOUT)) {
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Data sync is already being updated. Please refresh the page in a moment.'),
            ]);
        }

        try {
            // @phpstan-ignore-next-line
            if ($this->config->isDataSyncEnabled()) {
                return $result->setData(array_merge(['success' => true], $this->dataSyncState->getSnapshot()));
            }

            $wasComplete = $this->config->isContactsImportComplete();

            if ($wasComplete) {
                $this->dataSyncState->save([
                    'contacts_synchronized'           => 0,
                    'contacts_success'                => 0,
                    'contacts_failed'                 => 0,
                    'contacts_next_batch'             => 1,
                    'contacts_import_complete'        => false,
                    'contacts_all_batches_dispatched' => false,
                ]);
                $this->pendingResyncTracker->clear();
                $this->pendingDeleteTracker->clear();
            }

            $collection = $this->customerCollectionFactory->create();
            $collection->addFieldToFilter('website_id', $websiteId);
            $total = (int) $collection->getSize();

            $this->dataSyncState->save([
                'data_sync_enabled'   => true,
                'data_sync_state'     => Config::DATA_SYNC_STATE_LOADING,
                'contacts_row_state'  => Config::DATA_SYNC_STATE_LOADING,
                'contacts_total'      => $total,
                'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
            ]);

            if (!$wasComplete) {
                $this->resyncPendingCustomers();
                $this->resyncPendingDeletes();
            }

            $runId     = $this->dataSyncState->startNewRun();
            $nextBatch = $this->config->getContactsNextBatch();
            $this->publisher->publish(self::TOPIC_BULK_BATCH, ['batch' => $nextBatch, 'run_id' => $runId]);

            $this->monitoringLogger->logInfo(
                EventCode::DATA_SYNC_ENABLED,
                $this->monitoringLogger->buildData(['total' => $total])
            );
            $this->monitoringLogger->logInfo(
                EventCode::SEND_CONTACTS_BULK_STARTED,
                $this->monitoringLogger->buildData(['total' => $total, 'batch' => $nextBatch])
            );
        } catch (\Throwable $e) {
            $this->monitoringLogger->logError(
                EventCode::DATA_SYNC_FAILED,
                ThrowableFormatter::describe($e),
                $this->monitoringLogger->buildData()
            );
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Could not enable Data sync. Please try again.'),
            ]);
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }

        return $result->setData(array_merge(['success' => true], $this->dataSyncState->getSnapshot()));
    }

    /**
     * @return void
     */
    private function resyncPendingCustomers(): void
    {
        $customerIds = $this->pendingResyncTracker->getAll();
        foreach ($customerIds as $customerId) {
            $this->publisher->publish(self::TOPIC_SYNC, ['customer_id' => $customerId]);
        }
        $this->pendingResyncTracker->delete($customerIds);
    }

    /**
     * @return void
     */
    private function resyncPendingDeletes(): void
    {
        $pending     = $this->pendingDeleteTracker->getAll();
        $customerIds = [];
        foreach ($pending as $row) {
            $this->publisher->publish(self::TOPIC_DELETE, [
                'customer_id' => $row['customer_id'],
                'erase'       => $row['erase'],
                'storeId'     => $row['store_id'],
            ]);
            $customerIds[] = $row['customer_id'];
        }
        $this->pendingDeleteTracker->delete($customerIds);
    }

    /**
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }
}
