<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Setup;

use Yespo\Cdp\Model\Setup\DisconnectService;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * Class Uninstall
 * @package Yespo\Cdp\Setup
 */
class Uninstall implements UninstallInterface
{
    /**
     * Uninstall constructor.
     * @param DisconnectService $disconnectService
     */
    public function __construct(private readonly DisconnectService $disconnectService)
    {
    }

    /**
     * @param SchemaSetupInterface $setup
     * @param ModuleContextInterface $context
     * @return void
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context): void
    {
        $setup->startSetup();
        $this->disconnectService->reset();
        $setup->endSetup();
    }
}
