<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config\SystemOptionsResetter;

/**
 * Resets the System Options section to its default values.
 */
class ResetSystemOptions extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::yespo_cdp_options';

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param SystemOptionsResetter $resetter
     * @param Logger $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly SystemOptionsResetter $resetter,
        private readonly Logger $logger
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
            $this->resetter->reset();
            $this->messageManager->addSuccessMessage((string) __('System Settings were reset to the defaults.'));
            return $result->setData(['success' => true]);
        } catch (\Throwable $e) {
            $this->logger->error('Yespo CDP: system options reset failed: ' . ThrowableFormatter::describe($e));
            return $result->setData([
                'success' => false,
                'error'   => (string) __('Could not reset System Settings. Please try again later.'),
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
