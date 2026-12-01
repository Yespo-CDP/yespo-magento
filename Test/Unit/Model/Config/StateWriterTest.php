<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class StateWriterTest extends TestCase
{
    private AdapterInterface&MockObject $connection;
    private ReinitableConfigInterface&MockObject $appConfig;
    private Config&MockObject $config;
    private StateWriter $writer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->connection    = $this->createMock(AdapterInterface::class);
        $this->appConfig     = $this->createMock(ReinitableConfigInterface::class);
        $this->config        = $this->createMock(Config::class);
        $resource            = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'p_' . $table);

        $this->writer = new StateWriter($resource, $this->appConfig, $this->config);
    }

    /**
     * @return void
     */
    public function testSaveUpsertsTheDefaultScopeRow(): void
    {
        $this->connection->expects($this->once())->method('insertOnDuplicate')->with(
            'p_core_config_data',
            ['scope' => 'default', 'scope_id' => 0, 'path' => 'yespo_cdp/integration/enabled', 'value' => '0'],
            ['value']
        );

        $this->writer->save('yespo_cdp/integration/enabled', '0');
    }

    /**
     * @return void
     */
    public function testDeleteRemovesOnlyTheDefaultScopeRow(): void
    {
        $this->connection->expects($this->once())->method('delete')->with(
            'p_core_config_data',
            ['scope = ?' => 'default', 'scope_id = ?' => 0, 'path = ?' => 'yespo_cdp/integration/disabled_reason']
        );

        $this->writer->delete('yespo_cdp/integration/disabled_reason');
    }

    /**
     * @return void
     */
    public function testSavingDoesNotTouchTheCache(): void
    {
        $this->appConfig->expects($this->never())->method('reinit');

        $this->writer->save('yespo_cdp_options/advanced/connection_failure_count', '2');
    }

    /**
     * @return void
     */
    public function testCleanConfigCacheReinitsStoredConfigWhenTheOptionIsOn(): void
    {
        $this->config->method('isAutoCleanConfigCacheEnabledRaw')->willReturn(true);
        $this->appConfig->expects($this->once())->method('reinit');

        $this->assertTrue($this->writer->cleanConfigCache());
    }

    /**
     * @return void
     */
    public function testCleanConfigCacheLeavesTheCacheAloneWhenTheOptionIsOff(): void
    {
        $this->config->method('isAutoCleanConfigCacheEnabledRaw')->willReturn(false);
        $this->appConfig->expects($this->never())->method('reinit');

        $this->assertFalse($this->writer->cleanConfigCache());
    }
}
