<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Setup\DisconnectService;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Class Disconnect
 * @package Yespo\Cdp\Controller\Adminhtml\Setup
 */
class Disconnect extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::config_disconnect';

    /**
     * Disconnect constructor.
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param DisconnectService $disconnectService
     * @param Logger $logger
     * @param MonitoringLogger $monitoringLogger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly DisconnectService $disconnectService,
        private readonly Logger $logger,
        private readonly MonitoringLogger $monitoringLogger
    ) {
        parent::__construct($context);
    }

    /**
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->resultJsonFactory->create();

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
                return $result->setData([
                    'success' => false,
                    'error'   => (string) __(
                        'Disconnect did not fully complete. Check file/database permissions and try again.'
                    ),
                ]);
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
                $described,
                $this->monitoringLogger->buildData()
            );
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Disconnect failed. Please try again later.'),
            ]);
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
