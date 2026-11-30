<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Setup;

use Yespo\Cdp\Model\Queue\Topics;
use Yespo\Cdp\Model\Setup\DisconnectService;
use Yespo\Cdp\Setup\Uninstall;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Setup\Model\ModuleContext;
use Magento\Setup\Module\Setup;

/**
 * module:uninstall runs the same cleanup as Disconnect and drops the module tables.
 *
 * DDL is only recorded: a real DROP TABLE would wipe the test DB tables.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class UninstallTest extends AbstractYespoIntegrationTestCase
{
    /**
     * @return void
     */
    public function testUninstallRemovesTheModuleDataOnly(): void
    {
        $this->setRawConfig('yespo_cdp/integration/enabled', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
        $this->connection()->insert($this->table('yespo_cdp_pending_resync'), ['customer_id' => 1]);
        $otherConfig = (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM {$this->table('core_config_data')} WHERE path NOT LIKE 'yespo\\_cdp%'"
        );

        $realSetup = $this->objectManager->create(Setup::class);
        $dropped   = [];
        $ddl       = $this->createMock(AdapterInterface::class);
        $ddl->method('isTableExists')->willReturn(true);
        $ddl->method('dropTable')->willReturnCallback(
            function (string $table) use (&$dropped): bool {
                $dropped[] = $table;
                return true;
            }
        );
        $ddl->expects($this->once())->method('delete')
            ->with($realSetup->getTable('queue'), ['name IN (?)' => Topics::ALL]);
        $setup = $this->createMock(SchemaSetupInterface::class);
        $setup->method('getConnection')->willReturn($ddl);
        $setup->method('getTable')->willReturnCallback(static fn (string $name): string => $realSetup->getTable($name));

        $this->objectManager->create(Uninstall::class)->uninstall($setup, new ModuleContext('1.2.0'));

        $this->assertSame(
            array_map(static fn (string $name): string => $realSetup->getTable($name), DisconnectService::DATA_TABLES),
            $dropped
        );

        $this->assertSame('0', (string) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM {$this->table('core_config_data')} WHERE path LIKE 'yespo\\_cdp%'"
        ));
        $this->assertSame($otherConfig, (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM {$this->table('core_config_data')} WHERE path NOT LIKE 'yespo\\_cdp%'"
        ));
        $this->assertSame('0', (string) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM {$this->table('yespo_cdp_pending_resync')}"
        ));
        $this->assertSame([], array_values(array_filter(
            $this->curl->requests,
            static fn (array $request): bool => str_contains($request['uri'], '/api/')
        )));
    }
}
