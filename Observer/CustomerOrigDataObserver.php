<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Fills the stored values of an existing customer saved without them.
 *
 * CustomerRepository::save() sets them only since Magento 2.4.5.
 */
class CustomerOrigDataObserver implements ObserverInterface
{
    /**
     * @param Config $config
     * @param CustomerFactory $customerFactory
     * @param CustomerResource $customerResource
     * @param Logger $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly CustomerFactory $customerFactory,
        private readonly CustomerResource $customerResource,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            if (!$this->config->isEnabled() && !$this->config->isPaused()) {
                return;
            }

            $customer = $observer->getData('customer');
            if (!$customer instanceof Customer || (int) $customer->getId() <= 0 || !empty($customer->getOrigData())) {
                return;
            }
            $customerId = (int) $customer->getId();

            $stored = $this->customerFactory->create();
            $this->customerResource->load($stored, $customerId);
            if (!$stored->getId()) {
                return;
            }

            foreach ($stored->getData() as $field => $value) {
                $customer->setOrigData((string) $field, $value);
            }
        } catch (\Throwable $e) {
            $this->logger->error('CustomerOrigDataObserver: ' . ThrowableFormatter::describe($e));
        }
    }
}
