<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;

/**
 * Class DataSyncState
 * @package Yespo\Cdp\Model\Contact
 */
class DataSyncState
{
    /**
     * DataSyncState constructor.
     * @param Config $config
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param ReinitableConfigInterface $reinitableConfig
     */
    public function __construct(
        private readonly Config $config,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly ReinitableConfigInterface $reinitableConfig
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
        return [
            'dataSyncEnabled'      => $this->config->isDataSyncEnabled(),
            'sectionState'         => $this->config->getDataSyncState(),
            'contactsRowState'     => $this->config->getContactsRowState(),
            'total'                => $this->config->getContactsTotal(),
            'synchronized'         => $this->config->getContactsSynchronized(),
            'successCount'         => $this->config->getContactsSuccess(),
            'failed'               => $this->config->getContactsFailed(),
            'importComplete'       => $this->config->isContactsImportComplete(),
            'errorType'            => $this->config->getContactsErrorType(),
            'ordersRowState'       => $this->config->getOrdersRowState(),
            'ordersTotal'          => $this->config->getOrdersTotal(),
            'ordersSynchronized'   => $this->config->getOrdersSynchronized(),
            'ordersSuccessCount'   => $this->config->getOrdersSuccess(),
            'ordersFailed'         => $this->config->getOrdersFailed(),
            'ordersImportComplete' => $this->config->isOrdersImportComplete(),
            'ordersErrorType'      => $this->config->getOrdersErrorType(),
        ];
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
     * @param array<string, int|string|bool> $values
     *     value
     * @return void
     */
    public function save(array $values): void
    {
        foreach ($values as $suffix => $value) {
            $this->configWriter->save(
                'yespo_cdp_contacts/sync/' . $suffix,
                is_bool($value) ? ($value ? '1' : '0') : (string) $value,
                ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                0
            );
        }
        $this->cacheTypeList->cleanType('config');
        $this->reinitableConfig->reinit();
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
        foreach ($values as $suffix => $value) {
            $this->configWriter->save(
                'yespo_cdp_contacts/sync/' . $suffix,
                (string) $value,
                ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                0
            );
        }
    }
}
