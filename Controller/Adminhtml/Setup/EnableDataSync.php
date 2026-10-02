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
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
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
 * Class EnableDataSync
 * @package Yespo\Cdp\Controller\Adminhtml\Setup
 */
class EnableDataSync extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::config_general';

    private const TOPIC_CONTACT_BULK_BATCH = 'yespo.contact.bulk_batch';
    private const TOPIC_CONTACT_SYNC       = 'yespo.contact.sync';
    private const TOPIC_CONTACT_DELETE     = 'yespo.contact.delete';
    private const TOPIC_ORDER_BULK_BATCH   = 'yespo.order.bulk_batch';
    private const TOPIC_ORDER_SYNC         = 'yespo.order.sync';
    private const LOCK_NAME                = 'yespo_cdp_data_sync';
    private const LOCK_TIMEOUT             = 10;

    /**
     * EnableDataSync constructor.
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
     * @param PendingDeleteTracker $pendingDeleteTracker
     * @param PendingOrderResyncTracker $pendingOrderResyncTracker
     * @param LockManagerInterface $lockManager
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
        private readonly PendingDeleteTracker $pendingDeleteTracker,
        private readonly PendingOrderResyncTracker $pendingOrderResyncTracker,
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

            $contactsWereComplete = $this->config->isContactsImportComplete();
            $ordersWereComplete   = $this->config->isOrdersImportComplete();
            $wasComplete = $contactsWereComplete && $ordersWereComplete;

            if ($wasComplete) {
                $this->dataSyncState->save([
                    'contacts_synchronized'           => 0,
                    'contacts_success'                => 0,
                    'contacts_failed'                 => 0,
                    'contacts_next_batch'             => 1,
                    'contacts_import_complete'        => false,
                    'contacts_all_batches_dispatched' => false,
                    'contacts_row_state'              => Config::DATA_SYNC_STATE_DEFAULT,
                    'orders_synchronized'              => 0,
                    'orders_success'                   => 0,
                    'orders_failed'                    => 0,
                    'orders_next_batch'                => 1,
                    'orders_import_complete'           => false,
                    'orders_all_batches_dispatched'    => false,
                    'orders_row_state'                 => Config::DATA_SYNC_STATE_DEFAULT,
                ]);
                $this->pendingResyncTracker->clear();
                $this->pendingDeleteTracker->clear();
                $this->pendingOrderResyncTracker->clear();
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
            if (!$contactsWereComplete) {
                $stateToSave['contacts_row_state']  = Config::DATA_SYNC_STATE_LOADING;
                $stateToSave['contacts_error_type'] = Config::CONTACTS_ERROR_TYPE_NONE;
            } else {
                $stateToSave['orders_row_state']  = Config::DATA_SYNC_STATE_LOADING;
                $stateToSave['orders_error_type'] = Config::CONTACTS_ERROR_TYPE_NONE;
            }
            $this->dataSyncState->save($stateToSave);

            if (!$wasComplete) {
                $this->resyncPendingCustomers();
                $this->resyncPendingDeletes();
                $this->resyncPendingOrders();
            }

            $runId = $this->dataSyncState->startNewRun();

            if (!$contactsWereComplete) {
                $nextBatch = $this->config->getContactsNextBatch();
                $this->publisher->publish(
                    self::TOPIC_CONTACT_BULK_BATCH,
                    ['batch' => $nextBatch, 'run_id' => $runId]
                );
                $this->monitoringLogger->logInfo(
                    EventCode::SEND_CONTACTS_BULK_STARTED,
                    $this->monitoringLogger->buildData(['total' => $contactsTotal, 'batch' => $nextBatch])
                );
            } else {
                $nextBatch = $this->config->getOrdersNextBatch();
                $this->publisher->publish(
                    self::TOPIC_ORDER_BULK_BATCH,
                    ['batch' => $nextBatch, 'run_id' => $runId]
                );
                $this->monitoringLogger->logInfo(
                    EventCode::SEND_ORDERS_BULK_STARTED,
                    $this->monitoringLogger->buildData(['total' => $ordersTotal, 'batch' => $nextBatch])
                );
            }

            $this->monitoringLogger->logInfo(
                EventCode::DATA_SYNC_ENABLED,
                $this->monitoringLogger->buildData(['total' => $contactsTotal, 'ordersTotal' => $ordersTotal])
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
     * @param int $websiteId
     * @return int
     */
    private function countCustomers(int $websiteId): int
    {
        $collection = $this->customerCollectionFactory->create();
        $collection->addFieldToFilter('website_id', $websiteId);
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
     * @return void
     */
    private function resyncPendingCustomers(): void
    {
        $customerIds = $this->pendingResyncTracker->getAll();
        foreach ($customerIds as $customerId) {
            $this->publisher->publish(self::TOPIC_CONTACT_SYNC, ['customer_id' => $customerId]);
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
            $this->publisher->publish(self::TOPIC_CONTACT_DELETE, [
                'customer_id' => $row['customer_id'],
                'erase'       => $row['erase'],
                'storeId'     => $row['store_id'],
            ]);
            $customerIds[] = $row['customer_id'];
        }
        $this->pendingDeleteTracker->delete($customerIds);
    }

    /**
     * @return void
     */
    private function resyncPendingOrders(): void
    {
        $orderIds = $this->pendingOrderResyncTracker->getAll();
        foreach ($orderIds as $orderId) {
            $this->publisher->publish(self::TOPIC_ORDER_SYNC, ['order_id' => $orderId]);
        }
        $this->pendingOrderResyncTracker->delete($orderIds);
    }

    /**
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }
}
