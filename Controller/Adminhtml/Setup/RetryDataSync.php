<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;

/**
 * Restarts a failed contacts or orders import from its next batch.
 */
class RetryDataSync extends Action implements HttpPostActionInterface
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
     * @param Publisher $publisher
     * @param LockManagerInterface $lockManager
     * @param MonitoringLogger $monitoringLogger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly Config $config,
        private readonly DataSyncState $dataSyncState,
        private readonly Publisher $publisher,
        private readonly LockManagerInterface $lockManager,
        private readonly MonitoringLogger $monitoringLogger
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

        if (!$this->config->isDataSyncEnabledRaw()) {
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Data sync is disabled.'),
            ]);
        }

        if ($this->config->getContactsErrorTypeRaw() === Config::CONTACTS_ERROR_TYPE_INVALID_KEY
            || $this->config->getOrdersErrorTypeRaw() === Config::CONTACTS_ERROR_TYPE_INVALID_KEY
        ) {
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Reconnect the integration with a valid API key first.'),
            ]);
        }

        if (!$this->lockManager->lock(self::LOCK_NAME, self::LOCK_TIMEOUT)) {
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Data sync is already being updated. Please refresh the page in a moment.'),
            ]);
        }

        $retriedRow = $this->config->getOrdersErrorTypeRaw() !== Config::CONTACTS_ERROR_TYPE_NONE ? 'orders' : 'contacts';
        try {
            if ($retriedRow === 'orders') {
                $this->dataSyncState->save([
                    'data_sync_state'   => Config::DATA_SYNC_STATE_LOADING,
                    'orders_row_state'  => Config::DATA_SYNC_STATE_LOADING,
                    'orders_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
                ]);
                $runId = $this->dataSyncState->startNewRun();
                $this->publisher->publish(
                    self::TOPIC_ORDER_BULK_BATCH,
                    ['batch' => $this->config->getOrdersNextBatch(), 'run_id' => $runId]
                );
            } else {
                $this->dataSyncState->save([
                    'data_sync_state'     => Config::DATA_SYNC_STATE_LOADING,
                    'contacts_row_state'  => Config::DATA_SYNC_STATE_LOADING,
                    'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
                ]);
                $runId = $this->dataSyncState->startNewRun();
                $this->publisher->publish(
                    self::TOPIC_CONTACT_BULK_BATCH,
                    ['batch' => $this->config->getContactsNextBatch(), 'run_id' => $runId]
                );
            }
        } catch (\Throwable $e) {
            $this->monitoringLogger->logError(
                EventCode::DATA_SYNC_FAILED,
                ThrowableFormatter::describe($e),
                $this->monitoringLogger->buildData(['retry' => $retriedRow])
            );
            $error = ['success' => false, 'error' => (string) __('Could not restart Data sync. Please try again.')];
            try {
                $this->dataSyncState->markRowFailed($retriedRow);
                return $result->setData(array_merge($this->dataSyncState->getSnapshot(), $error));
            } catch (\Throwable) {
                return $result->setData($error);
            }
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }

        return $result->setData(array_merge(['success' => true], $this->dataSyncState->getSnapshot()));
    }

    /**
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }
}
