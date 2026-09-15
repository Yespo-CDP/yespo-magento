<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Adminhtml\Setup;

use Yespo\Cdp\Model\Config\Source\Groups;
use Yespo\Cdp\Model\Contact\CustomFieldRegistry;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Class RefreshOptionsCache
 * @package Yespo\Cdp\Controller\Adminhtml\Setup
 */
class RefreshOptionsCache extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Yespo_Cdp::config_general';

    /**
     * RefreshOptionsCache constructor.
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param TypeListInterface $cacheTypeList
     * @param CustomFieldRegistry $customFieldRegistry
     * @param Groups $groupsSource
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly TypeListInterface $cacheTypeList,
        private readonly CustomFieldRegistry $customFieldRegistry,
        private readonly Groups $groupsSource
    ) {
        parent::__construct($context);
    }

    /**
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->resultJsonFactory->create();

        $this->cacheTypeList->cleanType('config');

        $fieldsCount = count($this->customFieldRegistry->getFields());
        $groupsCount = count($this->groupsSource->toOptionArray());

        return $result->setData([
            'success'     => true,
            'groupsCount' => $groupsCount,
            'fieldsCount' => $fieldsCount,
        ]);
    }

    /**
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }
}
