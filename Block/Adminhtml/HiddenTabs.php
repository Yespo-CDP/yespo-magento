<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml;

use Yespo\Cdp\Model\Config;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

/**
 * Marks the config page while no API key is saved, so the account-dependent tabs stay hidden.
 */
class HiddenTabs extends Template
{
    /**
     * @param Context $context
     * @param Config $config
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return bool
     */
    public function isHidden(): bool
    {
        return !$this->config->isConnectedRaw();
    }
}
