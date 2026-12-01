<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Setup;

use Yespo\Cdp\Model\Queue\Topics;
use Yespo\Cdp\Model\Setup\DisconnectService;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * Removes the module data and tables from the database on module uninstall.
 */
class Uninstall implements UninstallInterface
{
    /**
     * @param DisconnectService $disconnectService
     */
    public function __construct(private readonly DisconnectService $disconnectService)
    {
    }

    /**
     * @param SchemaSetupInterface $setup
     * @param ModuleContextInterface $context
     * @return void
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context): void
    {
        $setup->startSetup();
        $this->disconnectService->reset(false);

        $connection = $setup->getConnection();
        foreach (DisconnectService::DATA_TABLES as $name) {
            $table = $setup->getTable($name);
            if ($connection->isTableExists($table)) {
                $connection->dropTable($table);
            }
        }

        $queueTable = $setup->getTable('queue');
        if ($connection->isTableExists($queueTable)) {
            $connection->delete($queueTable, ['name IN (?)' => Topics::ALL]);
        }

        $setup->endSetup();
    }
}
