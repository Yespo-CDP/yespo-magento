<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Contact\DataSyncResumer;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Setup\DisconnectService;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;

/**
 * Disconnects the store from Yespo and removes the local integration data.
 */
class Disconnect extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::config_disconnect';

    private const LOCK_TIMEOUT = 10;

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param DisconnectService $disconnectService
     * @param Logger $logger
     * @param MonitoringLogger $monitoringLogger
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly DisconnectService $disconnectService,
        private readonly Logger $logger,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly LockManagerInterface $lockManager
    ) {
        parent::__construct($context);
    }

    /**
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->resultJsonFactory->create();

        if (!$this->lockManager->lock(DataSyncResumer::LOCK_NAME, self::LOCK_TIMEOUT)) {
            $error = (string) __('Disconnect failed. Please try again later.');
            $this->messageManager->addErrorMessage($error);
            return $result->setData(['success' => false, 'error' => $error]);
        }

        try {
            return $this->disconnect($result);
        } finally {
            $this->lockManager->unlock(DataSyncResumer::LOCK_NAME);
        }
    }

    /**
     * @param Json $result
     * @return Json
     */
    private function disconnect(Json $result): Json
    {
        try {
            $remaining = $this->disconnectService->reset();

            if ($remaining !== []) {
                $detail = 'Disconnect incomplete; still present: ' . implode(', ', $remaining);
                $this->logger->error('Yespo CDP: ' . $detail);
                $this->monitoringLogger->logError(
                    EventCode::DISCONNECT_FAILED,
                    $detail,
                    $this->monitoringLogger->buildData()
                );
                $error = (string) __(
                    'Disconnect did not fully complete. Check file/database permissions and try again.'
                );
                $this->messageManager->addErrorMessage($error);
                return $result->setData(['success' => false, 'error' => $error]);
            }

            $this->monitoringLogger->logInfo(EventCode::DISCONNECT_SUCCESS, $this->monitoringLogger->buildData());
            $this->messageManager->addWarningMessage(
                (string) __('Please flush the cache (System > Cache Management > Flush Magento Cache, or at least Full Page Cache) so previously cached storefront pages stop showing the old Yespo script.')
            );
            return $result->setData(['success' => true]);
        } catch (\Throwable $e) {
            $described = ThrowableFormatter::describe($e);
            $this->logger->error('Yespo CDP: disconnect failed: ' . $described);
            $this->monitoringLogger->logError(
                EventCode::DISCONNECT_FAILED,
                ThrowableFormatter::describeForRemote($e),
                $this->monitoringLogger->buildData()
            );
            $error = (string) __('Disconnect failed. Please try again later.');
            $this->messageManager->addErrorMessage($error);
            return $result->setData(['success' => false, 'error' => $error]);
        }
    }

    /**
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }
}
