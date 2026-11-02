<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Setup;

use Yespo\Cdp\Setup\Uninstall;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Setup\Model\ModuleContext;
use Magento\Setup\Module\Setup;

/**
 * module:uninstall runs the same cleanup as Disconnect.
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

        $this->objectManager->create(Uninstall::class)->uninstall(
            $this->objectManager->create(Setup::class),
            new ModuleContext('1.2.0')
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
