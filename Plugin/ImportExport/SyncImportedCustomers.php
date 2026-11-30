<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Plugin\ImportExport;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Queue\RealtimeSyncDispatcher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\AbstractEntity;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Syncs customers changed or deleted by the customer import, which bypasses model events.
 */
class SyncImportedCustomers
{
    private const ENTITY_CUSTOMER  = 'customer';
    private const ENTITY_ADDRESS   = 'customer_address';
    private const ENTITY_COMPOSITE = 'customer_composite';

    private const CUSTOMER_EMAIL_COLUMN = 'email';
    private const WEBSITE_COLUMN        = '_website';
    private const ADDRESS_ID_COLUMN     = '_entity_id';

    private const IMPORT_DATA_TABLE = 'importexport_importdata';

    private const CLOCK_MARGIN_SECONDS = 5;

    private const CHUNK_SIZE = 1000;

    private int $depth = 0;

    /**
     * @param RealtimeSyncDispatcher $syncDispatcher
     * @param Config $config
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param ResourceConnection $resourceConnection
     * @param StoreManagerInterface $storeManager
     * @param Logger $logger
     */
    public function __construct(
        private readonly RealtimeSyncDispatcher $syncDispatcher,
        private readonly Config $config,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly ResourceConnection $resourceConnection,
        private readonly StoreManagerInterface $storeManager,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param AbstractEntity $subject
     * @param callable $proceed
     * @return mixed
     */
    public function aroundImportData(AbstractEntity $subject, callable $proceed): mixed
    {
        if ($this->depth > 0) {
            return $proceed();
        }

        $this->depth++;
        $snapshot = $this->snapshot($subject);
        try {
            return $proceed();
        } finally {
            $this->depth--;
            if ($snapshot !== null) {
                $this->dispatch($snapshot);
            }
        }
    }

    /**
     * @param AbstractEntity $subject
     * @return array{since: string, deleted: array<int, array{store_id: int, website_id: int}>,
     *     resetAbsent: array<int, array{store_id: int, website_id: int}>}|null
     */
    private function snapshot(AbstractEntity $subject): ?array
    {
        try {
            if (!$this->syncDispatcher->isTracking()) {
                return null;
            }

            $entity = (string) $subject->getEntityTypeCode();
            if (!in_array($entity, [self::ENTITY_CUSTOMER, self::ENTITY_ADDRESS, self::ENTITY_COMPOSITE], true)) {
                return null;
            }

            $deletes = in_array($subject->getBehavior(), [Import::BEHAVIOR_DELETE, Import::BEHAVIOR_CUSTOM], true);

            return [
                'since'       => gmdate('Y-m-d H:i:s', time() - self::CLOCK_MARGIN_SECONDS),
                'deleted'     => $deletes && $entity !== self::ENTITY_ADDRESS
                    ? $this->customersToDelete($subject, $entity)
                    : [],
                'resetAbsent' => $deletes && $entity === self::ENTITY_ADDRESS
                    ? $this->ownersOfDeletedDefaults($subject)
                    : [],
            ];
        } catch (\Throwable $e) {
            $this->logger->error('SyncImportedCustomers (snapshot): ' . ThrowableFormatter::describe($e));
            return null;
        }
    }

    /**
     * @param array{since: string, deleted: array<int, array{store_id: int, website_id: int}>,
     *     resetAbsent: array<int, array{store_id: int, website_id: int}>} $snapshot
     * @return void
     */
    private function dispatch(array $snapshot): void
    {
        try {
            $deleted = array_diff_key($snapshot['deleted'], $this->existing(array_keys($snapshot['deleted'])));
            foreach ($deleted as $customerId => $customer) {
                $this->syncDispatcher->customerDelete(
                    $customerId,
                    $this->isErase(),
                    $customer['store_id']
                );
            }

            if (!$this->config->isSyncOnUpdateEnabled()) {
                return;
            }

            $resetAbsent = $snapshot['resetAbsent'];
            $changed     = array_diff_key($resetAbsent + $this->changedSince($snapshot['since']), $deleted);
            foreach ($changed as $customerId => $customer) {
                if ($this->websiteScopeValidator->isCustomerWebsiteAllowed($customer['website_id'])) {
                    $this->syncDispatcher->customer(
                        $customerId,
                        $customer['store_id'],
                        isset($resetAbsent[$customerId])
                    );
                }
            }

            if ($deleted !== [] || $changed !== []) {
                $this->logger->info(sprintf(
                    'Yespo CDP: customer import - %d contact(s) queued for sync, %d for deletion.',
                    count($changed),
                    count($deleted)
                ));
            }
        } catch (\Throwable $e) {
            $this->logger->error('SyncImportedCustomers: ' . ThrowableFormatter::describe($e));
        }
    }

    /**
     * @return bool
     */
    private function isErase(): bool
    {
        return $this->config->getContactDeleteMode() === Config::CONTACT_DELETE_MODE_GDPR;
    }

    /**
     * @param AbstractEntity $subject
     * @param string $entity
     * @return array<int, array{store_id: int, website_id: int}>
     */
    private function customersToDelete(AbstractEntity $subject, string $entity): array
    {
        $websiteIds = $this->websiteIdsByCode();
        $emails     = [];
        foreach ($this->rows($subject, $entity) as $row) {
            if ($subject->getBehavior($row) !== Import::BEHAVIOR_DELETE) {
                continue;
            }
            $email     = strtolower(trim((string) ($row[self::CUSTOMER_EMAIL_COLUMN] ?? '')));
            $websiteId = $websiteIds[(string) ($row[self::WEBSITE_COLUMN] ?? '')] ?? null;
            if ($email !== ''
                && $websiteId !== null
                && $this->websiteScopeValidator->isCustomerWebsiteAllowed($websiteId)
            ) {
                $emails[$websiteId][$email] = true;
            }
        }

        $customers = [];
        foreach ($emails as $websiteId => $websiteEmails) {
            foreach (array_chunk(array_keys($websiteEmails), self::CHUNK_SIZE) as $chunk) {
                $customers += $this->fetchCustomers(
                    fn (Select $select): Select => $select
                        ->where('website_id = ?', $websiteId)
                        ->where('email IN (?)', $chunk)
                );
            }
        }

        return $customers;
    }

    /**
     * @param AbstractEntity $subject
     * @return array<int, array{store_id: int, website_id: int}>
     */
    private function ownersOfDeletedDefaults(AbstractEntity $subject): array
    {
        $addressIds = [];
        foreach ($this->rows($subject, self::ENTITY_ADDRESS) as $row) {
            $addressId = (int) ($row[self::ADDRESS_ID_COLUMN] ?? 0);
            if ($addressId > 0 && $subject->getBehavior($row) === Import::BEHAVIOR_DELETE) {
                $addressIds[$addressId] = true;
            }
        }

        $customers = [];
        foreach (array_chunk(array_keys($addressIds), self::CHUNK_SIZE) as $chunk) {
            $customers += $this->fetchCustomers(
                fn (Select $select): Select => $select
                    ->where('default_billing IN (?) OR default_shipping IN (?)', $chunk)
            );
        }

        return $customers;
    }

    /**
     * @param string $since
     * @return array<int, array{store_id: int, website_id: int}>
     */
    private function changedSince(string $since): array
    {
        $connection = $this->resourceConnection->getConnection();
        $changed    = $this->fetchCustomers(fn (Select $select): Select => $select->where('updated_at >= ?', $since));

        $ownerIds = $connection->fetchCol(
            $connection->select()
                ->distinct()
                ->from($this->resourceConnection->getTableName('customer_address_entity'), ['parent_id'])
                ->where('updated_at >= ?', $since)
        );
        $ownerIds = array_diff(array_map('intval', $ownerIds), array_keys($changed));
        foreach (array_chunk($ownerIds, self::CHUNK_SIZE) as $chunk) {
            $changed += $this->byIds($chunk);
        }

        return $changed;
    }

    /**
     * @param int[] $customerIds
     * @return array<int, array{store_id: int, website_id: int}>
     */
    private function existing(array $customerIds): array
    {
        $customers = [];
        foreach (array_chunk($customerIds, self::CHUNK_SIZE) as $chunk) {
            $customers += $this->byIds($chunk);
        }

        return $customers;
    }

    /**
     * @param int[] $customerIds
     * @return array<int, array{store_id: int, website_id: int}>
     */
    private function byIds(array $customerIds): array
    {
        return $this->fetchCustomers(fn (Select $select): Select => $select->where('entity_id IN (?)', $customerIds));
    }

    /**
     * @param callable(Select): Select $filter
     * @return array<int, array{store_id: int, website_id: int}>
     */
    private function fetchCustomers(callable $filter): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()->from(
            $this->resourceConnection->getTableName('customer_entity'),
            ['entity_id', 'store_id', 'website_id']
        );

        $customers = [];
        foreach ($connection->fetchAll($filter($select)) as $row) {
            $customers[(int) $row['entity_id']] = [
                'store_id'   => (int) $row['store_id'],
                'website_id' => (int) $row['website_id'],
            ];
        }

        return $customers;
    }

    /**
     * @param AbstractEntity $subject
     * @param string $entity
     * @return \Generator
     * @throws \Zend_Db_Statement_Exception
     */
    private function rows(AbstractEntity $subject, string $entity): \Generator
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from($this->resourceConnection->getTableName(self::IMPORT_DATA_TABLE), ['data'])
            ->where('entity = ?', $entity)
            ->order('id ASC');
        // getIds() exists since Magento 2.4.6
        // @phpstan-ignore-next-line function.alreadyNarrowedType
        $ids = method_exists($subject, 'getIds') ? $subject->getIds() : [];
        if ($ids !== []) {
            $select->where('id IN (?)', $ids);
        }

        $statement = $connection->query($select);
        while (($data = $statement->fetchColumn()) !== false) {
            $bunch = json_decode((string) $data, true);
            if (!is_array($bunch)) {
                continue;
            }
            foreach ($bunch as $row) {
                if (is_array($row)) {
                    yield $row;
                }
            }
        }
    }

    /**
     * @return array<string, int>
     */
    private function websiteIdsByCode(): array
    {
        $ids = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            $ids[(string) $website->getCode()] = (int) $website->getId();
        }

        return $ids;
    }
}
