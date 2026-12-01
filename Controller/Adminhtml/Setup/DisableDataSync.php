<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;

/**
 * Turns Data Sync off from the admin setup page.
 */
class DisableDataSync extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::config_general';

    private const LOCK_NAME    = 'yespo_cdp_data_sync';
    private const LOCK_TIMEOUT = 10;

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param DataSyncState $dataSyncState
     * @param MonitoringLogger $monitoringLogger
     * @param LockManagerInterface $lockManager
     * @param StateWriter $stateWriter
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly DataSyncState $dataSyncState,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly LockManagerInterface $lockManager,
        private readonly StateWriter $stateWriter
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

        if (!$this->lockManager->lock(self::LOCK_NAME, self::LOCK_TIMEOUT)) {
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Data sync is already being updated. Please refresh the page in a moment.'),
            ]);
        }

        try {
            $this->dataSyncState->save(['data_sync_enabled' => false]);
            $this->monitoringLogger->logInfo(
                EventCode::DATA_SYNC_DISABLED,
                $this->monitoringLogger->buildData()
            );
        } catch (\Throwable $e) {
            $this->monitoringLogger->logError(
                EventCode::DATA_SYNC_FAILED,
                ThrowableFormatter::describeForRemote($e),
                $this->monitoringLogger->buildData()
            );
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Could not disable Data sync. Please try again.'),
            ]);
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
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }
}
