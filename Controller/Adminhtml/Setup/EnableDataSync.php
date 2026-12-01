<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Contact\BulkSessionTracker;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
use Yespo\Cdp\Model\Queue\Consumer\PendingResyncConsumer;
use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Turns Data Sync on and queues the initial contacts and orders import.
 */
class EnableDataSync extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::config_general';

    private const TOPIC_CONTACT_BULK_BATCH = 'yespo.contact.bulk_batch';
    private const TOPIC_ORDER_BULK_BATCH   = 'yespo.order.bulk_batch';
    private const LOCK_NAME                = 'yespo_cdp_data_sync';
    private const LOCK_TIMEOUT             = 10;

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param Config $config
     * @param DataSyncState $dataSyncState
     * @param CustomerCollectionFactory $customerCollectionFactory
     * @param OrderCollectionFactory $orderCollectionFactory
     * @param StoreManagerInterface $storeManager
     * @param Publisher $publisher
     * @param MonitoringLogger $monitoringLogger
     * @param PendingResyncTracker $pendingResyncTracker
     * @param PendingOrderResyncTracker $pendingOrderResyncTracker
     * @param LockManagerInterface $lockManager
     * @param StateWriter $stateWriter
     * @param BulkSessionTracker $bulkSessionTracker
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly Config $config,
        private readonly DataSyncState $dataSyncState,
        private readonly CustomerCollectionFactory $customerCollectionFactory,
        private readonly OrderCollectionFactory $orderCollectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly Publisher $publisher,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly PendingResyncTracker $pendingResyncTracker,
        private readonly PendingOrderResyncTracker $pendingOrderResyncTracker,
        private readonly LockManagerInterface $lockManager,
        private readonly StateWriter $stateWriter,
        private readonly BulkSessionTracker $bulkSessionTracker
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

        $websiteId = $this->connectedWebsiteId();
        if ($websiteId === null) {
            return $result->setData(['success' => false, 'error' => $this->unavailableReason()]);
        }

        if ($this->config->isDataSyncEnabledRaw()) {
            return $result->setData(array_merge(['success' => true], $this->dataSyncState->getSnapshot()));
        }

        if (!$this->lockManager->lock(self::LOCK_NAME, self::LOCK_TIMEOUT)) {
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Data sync is already being updated. Please refresh the page in a moment.'),
            ]);
        }

        $startedRow = null;
        try {
            // @phpstan-ignore-next-line
            if ($this->config->isDataSyncEnabledRaw()) {
                return $result->setData(array_merge(['success' => true], $this->dataSyncState->getSnapshot()));
            }

            if ($this->connectedWebsiteId() !== $websiteId) {
                return $result->setData(['success' => false, 'error' => $this->unavailableReason()]);
            }

            $start      = $this->saveStartState($websiteId);
            $startedRow = $start['contactsWereComplete'] ? 'orders' : 'contacts';

            $this->startRun($start);
        } catch (\Throwable $e) {
            $this->monitoringLogger->logError(
                EventCode::DATA_SYNC_FAILED,
                ThrowableFormatter::describeForRemote($e),
                $this->monitoringLogger->buildData()
            );
            return $result->setData($this->failureData($startedRow));
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }

        if (!$this->stateWriter->cleanConfigCache()) {
            $this->_session->start();
            $this->messageManager->addWarningMessage(
                (string) __('Please flush the cache (System > Cache Management > Flush Magento Cache) so the storefront picks up the changed Data sync state.')
            );
        }

        return $result->setData(array_merge(['success' => true], $this->dataSyncState->getSnapshot()));
    }

    /**
     * @return int|null
     */
    private function connectedWebsiteId(): ?int
    {
        if (!$this->config->isConnectedRaw() || !$this->config->isEnabledRaw()) {
            return null;
        }

        return $this->config->getConnectedWebsiteIdRaw();
    }

    /**
     * @return string
     */
    private function unavailableReason(): string
    {
        if (!$this->config->isConnectedRaw()) {
            return (string) __('Connect the integration first.');
        }

        return match ($this->config->getDisabledReasonRaw()) {
            Config::DISABLED_REASON_INVALID_KEY => (string) __(
                'Invalid API key. Disable integration and try again using a valid API key with Full access '
                . 'permissions. The configuration will restart, but any data already transferred will not be lost.'
            ),
            Config::DISABLED_REASON_CONNECTION_FAILURE => (string) __(
                'Data transfer is paused: the Yespo API cannot be reached. It will resume automatically once the '
                . 'connection is restored. Data already transferred will not be lost.'
            ),
            default => (string) __('Connect the integration first.'),
        };
    }

    /**
     * @param int $websiteId
     * @return array{contactsWereComplete: bool, wasComplete: bool, contactsTotal: int, ordersTotal: int}
     */
    private function saveStartState(int $websiteId): array
    {
        $isFirstStart         = !$this->config->wasDataSyncEverStartedRaw();
        $contactsWereComplete = $this->config->isContactsImportCompleteRaw();
        $ordersWereComplete   = $this->config->isOrdersImportCompleteRaw();
        $wasComplete          = $contactsWereComplete && $ordersWereComplete;

        if ($wasComplete || $isFirstStart) {
            $this->resetCompletedRuns();
            if ($isFirstStart) {
                $this->bulkSessionTracker->clear();
            }
            $contactsWereComplete = false;
        }

        $contactsTotal = $this->countCustomers($websiteId);
        $ordersTotal   = $this->countOrders($websiteId);

        $stateToSave = [
            'data_sync_enabled'      => true,
            'data_sync_ever_started' => true,
            'data_sync_state'        => Config::DATA_SYNC_STATE_LOADING,
            'contacts_total'         => $contactsTotal,
            'orders_total'           => $ordersTotal,
        ];
        if (!$this->config->isContactsRunBatchSizeStored()) {
            $stateToSave['contacts_run_batch_size'] = $this->config->getContactsBulkBatchSize();
        }
        if (!$this->config->isOrdersRunBatchSizeStored()) {
            $stateToSave['orders_run_batch_size'] = $this->config->getOrdersBulkBatchSize();
        }
        if (!$contactsWereComplete) {
            $stateToSave['contacts_row_state']  = Config::DATA_SYNC_STATE_LOADING;
            $stateToSave['contacts_error_type'] = Config::CONTACTS_ERROR_TYPE_NONE;
        } else {
            $stateToSave['orders_row_state']  = Config::DATA_SYNC_STATE_LOADING;
            $stateToSave['orders_error_type'] = Config::CONTACTS_ERROR_TYPE_NONE;
        }
        $this->dataSyncState->save($stateToSave);

        return [
            'contactsWereComplete' => $contactsWereComplete,
            'wasComplete'          => $wasComplete,
            'contactsTotal'        => $contactsTotal,
            'ordersTotal'          => $ordersTotal,
        ];
    }

    /**
     * @param array{contactsWereComplete: bool, wasComplete: bool, contactsTotal: int, ordersTotal: int} $start
     * @return void
     */
    private function startRun(array $start): void
    {
        $this->publisher->publish(PendingResyncConsumer::TOPIC, []);

        $runId = $this->dataSyncState->startNewRun();

        $this->dispatchFirstBatch($start['contactsWereComplete'], $runId, $start['contactsTotal'], $start['ordersTotal']);

        $this->monitoringLogger->logInfo(
            EventCode::DATA_SYNC_ENABLED,
            $this->monitoringLogger->buildData(['total' => $start['contactsTotal'], 'ordersTotal' => $start['ordersTotal']])
        );
    }

    /**
     * @return void
     */
    private function resetCompletedRuns(): void
    {
        $this->dataSyncState->save([
            'contacts_synchronized'           => 0,
            'contacts_success'                => 0,
            'contacts_failed'                 => 0,
            'contacts_next_batch'             => 1,
            'contacts_last_id'                => '',
            'contacts_import_complete'        => false,
            'contacts_all_batches_dispatched' => false,
            'contacts_run_batch_size'         => '',
            'contacts_row_state'              => Config::DATA_SYNC_STATE_DEFAULT,
            'orders_synchronized'             => 0,
            'orders_success'                  => 0,
            'orders_failed'                   => 0,
            'orders_next_batch'               => 1,
            'orders_last_id'                  => '',
            'orders_import_complete'          => false,
            'orders_all_batches_dispatched'   => false,
            'orders_run_batch_size'           => '',
            'orders_row_state'                => Config::DATA_SYNC_STATE_DEFAULT,
            'contacts_error_type'             => Config::CONTACTS_ERROR_TYPE_NONE,
            'orders_error_type'               => Config::CONTACTS_ERROR_TYPE_NONE,
        ]);
        $this->pendingResyncTracker->clear();
        $this->pendingOrderResyncTracker->clear();
    }

    /**
     * @param bool $contactsWereComplete
     * @param string|int $runId
     * @param int $contactsTotal
     * @param int $ordersTotal
     * @return void
     */
    private function dispatchFirstBatch(
        bool $contactsWereComplete,
        string|int $runId,
        int $contactsTotal,
        int $ordersTotal
    ): void {
        if (!$contactsWereComplete) {
            $topic = self::TOPIC_CONTACT_BULK_BATCH;
            $nextBatch = $this->config->getContactsNextBatch();
            $event = EventCode::SEND_CONTACTS_BULK_STARTED;
            $total = $contactsTotal;
        } else {
            $topic = self::TOPIC_ORDER_BULK_BATCH;
            $nextBatch = $this->config->getOrdersNextBatch();
            $event = EventCode::SEND_ORDERS_BULK_STARTED;
            $total = $ordersTotal;
        }
        $this->publisher->publish($topic, ['batch' => $nextBatch, 'run_id' => $runId]);
        $this->monitoringLogger->logInfo(
            $event,
            $this->monitoringLogger->buildData(['total' => $total, 'batch' => $nextBatch])
        );
    }

    /**
     * @param string|null $startedRow
     * @return array<string, mixed>
     */
    private function failureData(?string $startedRow): array
    {
        $error = ['success' => false, 'error' => (string) __('Could not enable Data sync. Please try again.')];
        if ($startedRow === null) {
            return $error;
        }
        try {
            $this->dataSyncState->markRowFailed($startedRow);
            return array_merge($this->dataSyncState->getSnapshot(), $error);
        } catch (\Throwable) {
            return $error;
        }
    }

    /**
     * @param int $websiteId
     * @return int
     */
    private function countCustomers(int $websiteId): int
    {
        $collection = $this->customerCollectionFactory->create();
        if (!$this->config->areCustomersSharedAcrossWebsites()) {
            $collection->addFieldToFilter('website_id', $websiteId);
        }
        return (int) $collection->getSize();
    }

    /**
     * @param int $websiteId
     * @return int
     */
    private function countOrders(int $websiteId): int
    {
        try {
            $website = $this->storeManager->getWebsite($websiteId);
            /** @var \Magento\Store\Model\Website $website */
            $storeIds = array_map('intval', $website->getStoreIds());
        } catch (\Throwable) {
            return 0;
        }
        if ($storeIds === []) {
            return 0;
        }

        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('store_id', ['in' => $storeIds]);
        return (int) $collection->getSize();
    }

    /**
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }
}
