<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Setup;

use Yespo\Cdp\Model\Queue\Topics;
use Yespo\Cdp\Model\Setup\DisconnectService;
use Yespo\Cdp\Setup\Uninstall;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Uninstall resets the integration and drops the module tables.
 */
class UninstallTest extends TestCase
{
    private DisconnectService&MockObject $disconnectService;
    private SchemaSetupInterface&MockObject $setup;
    private ModuleContextInterface&MockObject $context;
    private AdapterInterface&MockObject $connection;
    private Uninstall $uninstall;

    protected function setUp(): void
    {
        $this->disconnectService = $this->createMock(DisconnectService::class);
        $this->setup              = $this->createMock(SchemaSetupInterface::class);
        $this->context            = $this->createMock(ModuleContextInterface::class);
        $this->connection         = $this->createMock(AdapterInterface::class);
        $this->setup->method('getConnection')->willReturn($this->connection);
        $this->setup->method('getTable')->willReturnArgument(0);

        $this->uninstall = new Uninstall($this->disconnectService);
    }

    public function testUninstallWrapsResetInStartAndEndSetup(): void
    {
        $callOrder = [];
        $this->setup->method('startSetup')->willReturnCallback(function () use (&$callOrder): void {
            $callOrder[] = 'startSetup';
        });
        $this->setup->method('endSetup')->willReturnCallback(function () use (&$callOrder): void {
            $callOrder[] = 'endSetup';
        });
        $this->disconnectService->method('reset')->with(false)->willReturnCallback(function () use (&$callOrder): array {
            $callOrder[] = 'reset';
            return [];
        });

        $this->uninstall->uninstall($this->setup, $this->context);

        $this->assertSame(['startSetup', 'reset', 'endSetup'], $callOrder);
    }

    public function testUninstallDropsTheModuleTablesAndQueueRows(): void
    {
        $this->connection->method('isTableExists')->willReturnCallback(
            static fn (string $table): bool => $table !== 'yespo_cdp_cart_guid'
        );
        $dropped = [];
        $this->connection->method('dropTable')->willReturnCallback(
            function (string $table) use (&$dropped): bool {
                $dropped[] = $table;
                return true;
            }
        );
        $this->connection->expects($this->once())->method('delete')
            ->with('queue', ['name IN (?)' => Topics::ALL]);

        $this->uninstall->uninstall($this->setup, $this->context);

        $this->assertSame(
            array_values(array_diff(DisconnectService::DATA_TABLES, ['yespo_cdp_cart_guid'])),
            $dropped
        );
    }
}
