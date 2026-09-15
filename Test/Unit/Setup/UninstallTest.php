<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Setup;

use Yespo\Cdp\Model\Setup\DisconnectService;
use Yespo\Cdp\Setup\Uninstall;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class UninstallTest
 * @package Yespo\Cdp\Test\Unit\Setup
 */
class UninstallTest extends TestCase
{
    private DisconnectService&MockObject $disconnectService;
    private SchemaSetupInterface&MockObject $setup;
    private ModuleContextInterface&MockObject $context;
    private Uninstall $uninstall;

    protected function setUp(): void
    {
        $this->disconnectService = $this->createMock(DisconnectService::class);
        $this->setup              = $this->createMock(SchemaSetupInterface::class);
        $this->context            = $this->createMock(ModuleContextInterface::class);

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
        $this->disconnectService->method('reset')->willReturnCallback(function () use (&$callOrder): array {
            $callOrder[] = 'reset';
            return [];
        });

        $this->uninstall->uninstall($this->setup, $this->context);

        $this->assertSame(['startSetup', 'reset', 'endSetup'], $callOrder);
    }
}
