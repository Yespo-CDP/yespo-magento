<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DataSyncStateTest extends TestCase
{
    private Config&MockObject $config;
    private WriterInterface&MockObject $configWriter;
    private TypeListInterface&MockObject $cacheTypeList;
    private ReinitableConfigInterface&MockObject $reinitableConfig;
    private DataSyncState $dataSyncState;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config           = $this->createMock(Config::class);
        $this->configWriter     = $this->createMock(WriterInterface::class);
        $this->cacheTypeList    = $this->createMock(TypeListInterface::class);
        $this->reinitableConfig = $this->createMock(ReinitableConfigInterface::class);

        $this->dataSyncState = new DataSyncState(
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->reinitableConfig
        );
    }

    public function testGetSnapshotReadsAllFieldsFromConfig(): void
    {
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('getDataSyncState')->willReturn(Config::DATA_SYNC_STATE_LOADING);
        $this->config->method('getContactsRowState')->willReturn(Config::DATA_SYNC_STATE_LOADING);
        $this->config->method('getContactsTotal')->willReturn(100);
        $this->config->method('getContactsSynchronized')->willReturn(40);
        $this->config->method('getContactsSuccess')->willReturn(38);
        $this->config->method('getContactsFailed')->willReturn(2);
        $this->config->method('isContactsImportComplete')->willReturn(false);
        $this->config->method('getContactsErrorType')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);
        $this->config->method('getOrdersRowState')->willReturn(Config::DATA_SYNC_STATE_DEFAULT);
        $this->config->method('getOrdersTotal')->willReturn(0);
        $this->config->method('getOrdersSynchronized')->willReturn(0);
        $this->config->method('getOrdersSuccess')->willReturn(0);
        $this->config->method('getOrdersFailed')->willReturn(0);
        $this->config->method('isOrdersImportComplete')->willReturn(false);
        $this->config->method('getOrdersErrorType')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);

        $this->assertSame([
            'dataSyncEnabled'      => true,
            'sectionState'         => Config::DATA_SYNC_STATE_LOADING,
            'contactsRowState'     => Config::DATA_SYNC_STATE_LOADING,
            'total'                => 100,
            'synchronized'         => 40,
            'successCount'         => 38,
            'failed'               => 2,
            'importComplete'       => false,
            'errorType'            => Config::CONTACTS_ERROR_TYPE_NONE,
            'ordersRowState'       => Config::DATA_SYNC_STATE_DEFAULT,
            'ordersTotal'          => 0,
            'ordersSynchronized'   => 0,
            'ordersSuccessCount'   => 0,
            'ordersFailed'         => 0,
            'ordersImportComplete' => false,
            'ordersErrorType'      => Config::CONTACTS_ERROR_TYPE_NONE,
        ], $this->dataSyncState->getSnapshot());
    }

    public function testGetLiveSnapshotReadsStateFieldsFromRawConfigGetters(): void
    {
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getDataSyncStateRaw')->willReturn(Config::DATA_SYNC_STATE_LOADING);
        $this->config->method('getContactsRowStateRaw')->willReturn(Config::DATA_SYNC_STATE_LOADING);
        $this->config->method('getContactsTotalRaw')->willReturn(100);
        $this->config->method('getContactsSynchronized')->willReturn(40);
        $this->config->method('getContactsSuccess')->willReturn(38);
        $this->config->method('getContactsFailed')->willReturn(2);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(false);
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);
        $this->config->method('getOrdersRowStateRaw')->willReturn(Config::DATA_SYNC_STATE_DEFAULT);
        $this->config->method('getOrdersTotalRaw')->willReturn(0);
        $this->config->method('getOrdersSynchronized')->willReturn(0);
        $this->config->method('getOrdersSuccess')->willReturn(0);
        $this->config->method('getOrdersFailed')->willReturn(0);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn(false);
        $this->config->method('getOrdersErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);

        $this->assertSame([
            'dataSyncEnabled'      => true,
            'sectionState'         => Config::DATA_SYNC_STATE_LOADING,
            'contactsRowState'     => Config::DATA_SYNC_STATE_LOADING,
            'total'                => 100,
            'synchronized'         => 40,
            'successCount'         => 38,
            'failed'               => 2,
            'importComplete'       => false,
            'errorType'            => Config::CONTACTS_ERROR_TYPE_NONE,
            'ordersRowState'       => Config::DATA_SYNC_STATE_DEFAULT,
            'ordersTotal'          => 0,
            'ordersSynchronized'   => 0,
            'ordersSuccessCount'   => 0,
            'ordersFailed'         => 0,
            'ordersImportComplete' => false,
            'ordersErrorType'      => Config::CONTACTS_ERROR_TYPE_NONE,
        ], $this->dataSyncState->getLiveSnapshot());
    }

    public function testSaveWritesEachValueAtDefaultScopeAndFlushesConfigCacheOnce(): void
    {
        $savedPaths = [];
        $this->configWriter->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (string $path, string $value, string $scope, int $scopeId) use (&$savedPaths): void {
                $this->assertSame(ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scope);
                $this->assertSame(0, $scopeId);
                $savedPaths[$path] = $value;
            }
        );
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');
        $this->reinitableConfig->expects($this->once())->method('reinit');

        $this->dataSyncState->save([
            'data_sync_enabled' => true,
            'contacts_total'    => 100,
        ]);

        $this->assertSame([
            'yespo_cdp_contacts/sync/data_sync_enabled' => '1',
            'yespo_cdp_contacts/sync/contacts_total'    => '100',
        ], $savedPaths);
    }

    public function testStartNewRunBumpsRunIdAndPersistsIt(): void
    {
        $this->config->method('getDataSyncRunId')->willReturn(4);

        $this->configWriter->expects($this->once())->method('save')
            ->with('yespo_cdp_contacts/sync/data_sync_run_id', '5', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');
        $this->reinitableConfig->expects($this->once())->method('reinit');

        $this->assertSame(5, $this->dataSyncState->startNewRun());
    }

    public function testSaveConvertsFalseBooleanToZeroString(): void
    {
        $this->configWriter->expects($this->once())->method('save')
            ->with('yespo_cdp_contacts/sync/data_sync_enabled', '0', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);

        $this->dataSyncState->save(['data_sync_enabled' => false]);
    }

    public function testSaveFlushesConfigCacheEvenWithEmptyValues(): void
    {
        $this->configWriter->expects($this->never())->method('save');
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');
        $this->reinitableConfig->expects($this->once())->method('reinit');

        $this->dataSyncState->save([]);
    }

    public function testSaveProgressWritesEachValueWithoutFlushingConfigCache(): void
    {
        $savedPaths = [];
        $this->configWriter->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (string $path, string $value, string $scope, int $scopeId) use (&$savedPaths): void {
                $this->assertSame(ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scope);
                $this->assertSame(0, $scopeId);
                $savedPaths[$path] = $value;
            }
        );
        $this->cacheTypeList->expects($this->never())->method('cleanType');
        $this->reinitableConfig->expects($this->never())->method('reinit');

        $this->dataSyncState->saveProgress([
            'contacts_next_batch'   => '3',
            'contacts_synchronized' => '4001',
        ]);

        $this->assertSame([
            'yespo_cdp_contacts/sync/contacts_next_batch'   => '3',
            'yespo_cdp_contacts/sync/contacts_synchronized' => '4001',
        ], $savedPaths);
    }
}
