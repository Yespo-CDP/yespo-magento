<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DataSyncStateTest extends TestCase
{
    private Config&MockObject $config;
    private AdapterInterface&MockObject $connection;
    private DataSyncState $dataSyncState;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config           = $this->createMock(Config::class);
        $this->connection       = $this->createMock(AdapterInterface::class);
        $resource               = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->dataSyncState = new DataSyncState(
            $this->config,
            $resource
        );
    }

    public function testGetSnapshotReadsAllFieldsFromConfig(): void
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

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, string>
     */
    private function byPath(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $this->assertSame(ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $row['scope']);
            $this->assertSame(0, $row['scope_id']);
            $out[(string) $row['path']] = (string) $row['value'];
        }
        return $out;
    }

    public function testSaveWritesAllValuesWithOneStatementAtDefaultScope(): void
    {
        $captured = [];
        $this->connection->expects($this->once())->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows, array $update) use (&$captured): int {
                $this->assertSame('core_config_data', $table);
                $this->assertSame(['value'], $update);
                $captured = $rows;
                return 2;
            }
        );

        $this->dataSyncState->save([
            'data_sync_enabled' => true,
            'contacts_total'    => 100,
        ]);

        $this->assertSame([
            'yespo_cdp_contacts/sync/data_sync_enabled' => '1',
            'yespo_cdp_contacts/sync/contacts_total'    => '100',
        ], $this->byPath($captured));
    }

    public function testStartNewRunBumpsRunIdAndPersistsIt(): void
    {
        $this->config->method('getDataSyncRunId')->willReturn(4);
        $captured = [];
        $this->connection->expects($this->once())->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows) use (&$captured): int {
                $captured = $rows;
                return 1;
            }
        );

        $this->assertSame(5, $this->dataSyncState->startNewRun());
        $this->assertSame(['yespo_cdp_contacts/sync/data_sync_run_id' => '5'], $this->byPath($captured));
    }

    public function testSaveConvertsFalseBooleanToZeroString(): void
    {
        $captured = [];
        $this->connection->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows) use (&$captured): int {
                $captured = $rows;
                return 1;
            }
        );

        $this->dataSyncState->save(['data_sync_enabled' => false]);

        $this->assertSame(['yespo_cdp_contacts/sync/data_sync_enabled' => '0'], $this->byPath($captured));
    }

    public function testSaveWithEmptyValuesDoesNotTouchTheDatabase(): void
    {
        $this->connection->expects($this->never())->method('insertOnDuplicate');

        $this->dataSyncState->save([]);
        $this->dataSyncState->saveProgress([]);
    }

    public function testSaveProgressWritesAllValuesWithOneStatement(): void
    {
        $captured = [];
        $this->connection->expects($this->once())->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows) use (&$captured): int {
                $captured = $rows;
                return 2;
            }
        );

        $this->dataSyncState->saveProgress([
            'contacts_next_batch'   => '3',
            'contacts_synchronized' => '4001',
        ]);

        $this->assertSame([
            'yespo_cdp_contacts/sync/contacts_next_batch'   => '3',
            'yespo_cdp_contacts/sync/contacts_synchronized' => '4001',
        ], $this->byPath($captured));
    }

    public function testMarkRowFailedPutsTheRowIntoTheRetryableBatchErrorState(): void
    {
        $captured = [];
        $this->connection->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows) use (&$captured): int {
                $captured = $rows;
                return 3;
            }
        );

        $this->dataSyncState->markRowFailed('orders');

        $this->assertSame([
            'yespo_cdp_contacts/sync/orders_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'yespo_cdp_contacts/sync/data_sync_state'   => Config::DATA_SYNC_STATE_ERROR,
            'yespo_cdp_contacts/sync/orders_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
        ], $this->byPath($captured));
    }

    /**
     * @param bool $contactsComplete
     * @param bool $ordersComplete
     * @param string|null $row
     * @return void
     * @dataProvider invalidKeyRowProvider
     */
    #[DataProvider('invalidKeyRowProvider')]
    public function testMarkActiveRowInvalidKeyMarksTheRowBeingImported(
        bool $contactsComplete,
        bool $ordersComplete,
        ?string $row
    ): void {
        $this->config->method('isContactsImportCompleteRaw')->willReturn($contactsComplete);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn($ordersComplete);

        $written = null;
        $this->connection->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows) use (&$written): int {
                $written = array_column($rows, 'value', 'path');
                return count($rows);
            }
        );

        $this->dataSyncState->markActiveRowInvalidKey();

        if ($row === null) {
            $this->assertNull($written);
            return;
        }
        $this->assertSame([
            'yespo_cdp_contacts/sync/' . $row . '_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'yespo_cdp_contacts/sync/data_sync_state'         => Config::DATA_SYNC_STATE_ERROR,
            'yespo_cdp_contacts/sync/' . $row . '_error_type' => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
        ], $written);
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: string|null}>
     */
    public static function invalidKeyRowProvider(): array
    {
        return [
            'contacts import running' => [false, false, 'contacts'],
            'orders import running'   => [true, false, 'orders'],
            'both imports complete'   => [true, true, null],
        ];
    }

    public function testIncrementAddsToTheStoredCountersInOneStatement(): void
    {
        $this->connection->expects($this->once())->method('insertOnDuplicate')->with(
            'core_config_data',
            [
                ['scope' => 'default', 'scope_id' => 0, 'path' => 'yespo_cdp_contacts/sync/contacts_success', 'value' => '90'],
                ['scope' => 'default', 'scope_id' => 0, 'path' => 'yespo_cdp_contacts/sync/contacts_failed', 'value' => '10'],
            ],
            $this->callback(static function (array $fields): bool {
                $expr = $fields['value'] ?? null;
                return $expr instanceof \Zend_Db_Expr && str_contains((string) $expr, '+ VALUES(`value`)');
            })
        );

        $this->dataSyncState->increment(['contacts_success' => 90, 'contacts_failed' => 10]);
    }

    public function testIncrementSkipsZeroDeltas(): void
    {
        $this->connection->expects($this->never())->method('insertOnDuplicate');

        $this->dataSyncState->increment(['contacts_failed' => 0]);
    }
}
