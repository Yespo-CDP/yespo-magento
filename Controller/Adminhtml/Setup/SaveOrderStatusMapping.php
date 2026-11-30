<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Config\Model\Config\Factory as ConfigFactory;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Saves the order status mapping without leaving the page, so a failed save keeps the selections.
 */
class SaveOrderStatusMapping extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::yespo_cdp_orders';

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param ConfigFactory $configFactory
     * @param Config $config
     * @param Logger $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly ConfigFactory $configFactory,
        private readonly Config $config,
        private readonly Logger $logger
    ) {
        parent::__construct($context);
    }

    /**
     * @return Json
     */
    public function execute(): Json
    {
        $result  = $this->resultJsonFactory->create();
        $mapping = $this->getRequest()->getParam('mapping');
        if (!is_array($mapping) || $mapping === []) {
            return $result->setData(['success' => false]);
        }

        $rows = [];
        foreach ($mapping as $magentoStatus => $yespoStatus) {
            $rows[(string) $magentoStatus] = [
                'magento_status' => (string) $magentoStatus,
                'yespo_status'   => is_string($yespoStatus) ? $yespoStatus : '',
            ];
        }

        try {
            $this->configFactory->create(['data' => [
                'section' => 'yespo_cdp_orders',
                'website' => null,
                'store'   => null,
                'groups'  => ['sync' => ['fields' => ['order_status_mapping' => ['value' => $rows]]]],
            ]])->save();

            return $result->setData([
                'success' => true,
                'mapping' => (object) $this->config->getOrderStatusMapping(),
                'locked'  => $this->config->isDataSyncLockedRaw(),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Yespo CDP: order status mapping not saved: ' . ThrowableFormatter::describe($e));

            return $result->setData(['success' => false]);
        }
    }
}
