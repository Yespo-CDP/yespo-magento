<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;

/**
 * Keeps the progress and error state of the contacts and orders import.
 */
class DataSyncState
{
    /**
     * @param Config $config
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array{dataSyncEnabled: bool, sectionState: string, contactsRowState: string,
     *     total: int, synchronized: int, successCount: int, failed: int, importComplete: bool,
     *     errorType: string, ordersRowState: string, ordersTotal: int, ordersSynchronized: int,
     *     ordersSuccessCount: int, ordersFailed: int, ordersImportComplete: bool, ordersErrorType: string}
     */
    public function getSnapshot(): array
    {
        return $this->getLiveSnapshot();
    }

    /**
     * @return array{dataSyncEnabled: bool, sectionState: string, contactsRowState: string,
     *     total: int, synchronized: int, successCount: int, failed: int, importComplete: bool,
     *     errorType: string, ordersRowState: string, ordersTotal: int, ordersSynchronized: int,
     *     ordersSuccessCount: int, ordersFailed: int, ordersImportComplete: bool, ordersErrorType: string}
     */
    public function getLiveSnapshot(): array
    {
        return [
            'dataSyncEnabled'      => $this->config->isDataSyncEnabledRaw(),
            'sectionState'         => $this->config->getDataSyncStateRaw(),
            'contactsRowState'     => $this->config->getContactsRowStateRaw(),
            'total'                => $this->config->getContactsTotalRaw(),
            'synchronized'         => $this->config->getContactsSynchronized(),
            'successCount'         => $this->config->getContactsSuccess(),
            'failed'               => $this->config->getContactsFailed(),
            'importComplete'       => $this->config->isContactsImportCompleteRaw(),
            'errorType'            => $this->config->getContactsErrorTypeRaw(),
            'ordersRowState'       => $this->config->getOrdersRowStateRaw(),
            'ordersTotal'          => $this->config->getOrdersTotalRaw(),
            'ordersSynchronized'   => $this->config->getOrdersSynchronized(),
            'ordersSuccessCount'   => $this->config->getOrdersSuccess(),
            'ordersFailed'         => $this->config->getOrdersFailed(),
            'ordersImportComplete' => $this->config->isOrdersImportCompleteRaw(),
            'ordersErrorType'      => $this->config->getOrdersErrorTypeRaw(),
        ];
    }

    /**
     * @param string $row
     * @return void
     */
    public function markRowFailed(string $row): void
    {
        $this->save([
            $row . '_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'    => Config::DATA_SYNC_STATE_ERROR,
            $row . '_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
        ]);
    }

    /**
     * @param array<string, int|string|bool> $values
     *     value
     * @return void
     */
    public function save(array $values): void
    {
        $this->upsert($values);
    }

    /**
     * @return int
     */
    public function startNewRun(): int
    {
        $next = $this->config->getDataSyncRunId() + 1;
        $this->save(['data_sync_run_id' => $next]);
        return $next;
    }

    /**
     * @param array<string, int|string> $values
     * @return void
     */
    public function saveProgress(array $values): void
    {
        $this->upsert($values);
    }

    /**
     * @param array<string, int|string|bool> $values
     * @return void
     */
    private function upsert(array $values): void
    {
        $rows = [];
        foreach ($values as $suffix => $value) {
            $rows[] = [
                'scope'    => ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                'scope_id' => 0,
                'path'     => 'yespo_cdp_contacts/sync/' . $suffix,
                'value'    => is_bool($value) ? (string) (int) $value : (string) $value,
            ];
        }
        if ($rows === []) {
            return;
        }

        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->resourceConnection->getTableName('core_config_data'),
            $rows,
            ['value']
        );
    }
}
