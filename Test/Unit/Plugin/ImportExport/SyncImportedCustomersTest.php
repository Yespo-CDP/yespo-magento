<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Plugin\ImportExport;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Queue\RealtimeSyncDispatcher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Yespo\Cdp\Plugin\ImportExport\SyncImportedCustomers;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\ImportExport\Model\Import\AbstractEntity;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SyncImportedCustomersTest extends TestCase
{
    private RealtimeSyncDispatcher&MockObject $dispatcher;
    private Config&MockObject $config;
    private WebsiteScopeValidator&MockObject $scopeValidator;
    private Logger&MockObject $logger;
    private SyncImportedCustomers $plugin;

    /**
     * @var array<int, array{email: string, store_id: int, website_id: int, updated: bool}>
     */
    private array $customers = [];

    /**
     * @var array<int, array{billing: int, shipping: int}>
     */
    private array $defaults = [];

    /**
     * fetchCol returns strings
     *
     * @var string[]
     */
    private array $addressOwnersUpdated = [];

    /**
     * @var list<string>
     */
    private array $importData = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->dispatcher     = $this->createMock(RealtimeSyncDispatcher::class);
        $this->config         = $this->createMock(Config::class);
        $this->scopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->logger         = $this->createMock(Logger::class);

        $this->dispatcher->method('isTracking')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('getContactDeleteMode')->willReturn(Config::CONTACT_DELETE_MODE_GDPR);
        $this->scopeValidator->method('isCustomerWebsiteAllowed')->willReturnCallback(static fn (int $id): bool => $id === 1);

        $this->rebuildPlugin();
    }

    /**
     * @return AdapterInterface&MockObject
     */
    private function connection(): AdapterInterface&MockObject
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn (): Select => $this->select());
        $connection->method('fetchAll')->willReturnCallback(
            fn (Select $select): array => $this->customerRows($this->wheresOf($select))
        );
        $connection->method('fetchCol')->willReturnCallback(fn (): array => $this->addressOwnersUpdated);
        $connection->method('query')->willReturnCallback(function (): \Zend_Db_Statement_Interface {
            $rows      = $this->importData;
            $statement = $this->createMock(\Zend_Db_Statement_Interface::class);
            $statement->method('fetchColumn')->willReturnCallback(static function () use (&$rows) {
                return $rows === [] ? false : array_shift($rows);
            });
            return $statement;
        });

        return $connection;
    }

    /**
     * @var array<int, list<array{string, mixed}>>
     */
    private array $wheres = [];

    /**
     * @return Select&MockObject
     */
    private function select(): Select&MockObject
    {
        $select = $this->createMock(Select::class);
        $id     = spl_object_id($select);
        $this->wheres[$id] = [];
        $select->method('from')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('where')->willReturnCallback(function (string $cond, mixed $value = null) use ($select, $id) {
            $this->wheres[$id][] = [$cond, $value];
            return $select;
        });

        return $select;
    }

    /**
     * @param Select $select
     * @return list<array{string, mixed}>
     */
    private function wheresOf(Select $select): array
    {
        return $this->wheres[spl_object_id($select)] ?? [];
    }

    /**
     * @param list<array{string, mixed}> $wheres
     * @return list<array{entity_id: int, store_id: int, website_id: int}>
     */
    private function customerRows(array $wheres): array
    {
        $rows = [];
        foreach ($this->customers as $id => $customer) {
            if ($this->rowMatches($id, $customer, $wheres)) {
                $rows[] = [
                    'entity_id'  => $id,
                    'store_id'   => $customer['store_id'],
                    'website_id' => $customer['website_id'],
                ];
            }
        }

        return $rows;
    }

    /**
     * @param int $id
     * @param array{email: string, store_id: int, website_id: int, updated: bool} $customer
     * @param list<array{string, mixed}> $wheres
     * @return bool
     */
    private function rowMatches(int $id, array $customer, array $wheres): bool
    {
        foreach ($wheres as [$cond, $value]) {
            $ok = match ($cond) {
                'updated_at >= ?'                                  => $customer['updated'],
                'entity_id IN (?)'                                 => in_array($id, (array) $value, true),
                'website_id = ?'                                   => $customer['website_id'] === $value,
                'email IN (?)'                                     => in_array(
                    $customer['email'],
                    (array) $value,
                    true
                ),
                'default_billing IN (?) OR default_shipping IN (?)' => isset($this->defaults[$id])
                    && array_intersect(array_values($this->defaults[$id]), (array) $value) !== [],
                default                                            => false,
            };
            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string $entityCode
     * @param string $behavior
     * @return AbstractEntity&MockObject
     */
    private function entity(string $entityCode, string $behavior): AbstractEntity&MockObject
    {
        $entity = $this->createMock(AbstractEntity::class);
        $entity->method('getEntityTypeCode')->willReturn($entityCode);
        if (method_exists(AbstractEntity::class, 'getIds')) {
            $entity->method('getIds')->willReturn([]);
        }
        $entity->method('getBehavior')->willReturnCallback(
            static function (?array $row = null) use ($behavior): string {
                if ($row !== null && $behavior === 'custom') {
                    return strtolower((string) ($row['_action'] ?? '')) === 'delete' ? 'delete' : 'add_update';
                }
                return $behavior;
            }
        );

        return $entity;
    }

    /**
     * @param array<int, array{email: string, store_id: int, website_id: int, updated: bool}> $customers
     * @return void
     */
    private function givenCustomers(array $customers): void
    {
        $this->customers = $customers;
    }

    /**
     * @return void
     */
    public function testUpdatedCustomersAreQueuedAfterAnAddUpdateImport(): void
    {
        $entity = $this->entity('customer', 'add_update');
        $this->givenCustomers([
            5 => ['email' => 'a@example.com', 'store_id' => 1, 'website_id' => 1, 'updated' => false],
        ]);

        $queued = [];
        $this->dispatcher->method('customer')->willReturnCallback(
            static function (int $id, int $storeId, bool $reset) use (&$queued): void {
                $queued[] = [$id, $storeId, $reset];
            }
        );
        $this->dispatcher->expects($this->never())->method('customerDelete');

        $result = $this->plugin->aroundImportData($entity, function (): bool {
            $this->customers[5]['updated'] = true;
            $this->customers[6] = ['email' => 'new@example.com', 'store_id' => 2, 'website_id' => 1, 'updated' => true];
            $this->customers[7] =
                ['email' => 'other@example.com', 'store_id' => 3, 'website_id' => 2, 'updated' => true];
            return true;
        });

        $this->assertTrue($result);
        $this->assertSame([[5, 1, false], [6, 2, false]], $queued);
    }

    /**
     * @return void
     */
    public function testCustomersOfChangedAddressesAreQueued(): void
    {
        $entity = $this->entity('customer_address', 'add_update');
        $this->givenCustomers([
            9 => ['email' => 'a@example.com', 'store_id' => 1, 'website_id' => 1, 'updated' => false],
        ]);
        $this->addressOwnersUpdated = ['9'];

        $this->dispatcher->expects($this->once())->method('customer')->with(9, 1, false);

        $this->plugin->aroundImportData($entity, static fn (): bool => true);
    }

    /**
     * @return void
     */
    public function testCustomersDeletedByTheImportAreDeletedInYespo(): void
    {
        $entity = $this->entity('customer', 'delete');
        $this->givenCustomers([
            11 => ['email' => 'gone@example.com', 'store_id' => 1, 'website_id' => 1, 'updated' => false],
            12 => ['email' => 'kept@example.com', 'store_id' => 1, 'website_id' => 1, 'updated' => false],
        ]);
        $this->importData = [(string) json_encode([
            ['email' => ' Gone@Example.COM ', '_website' => 'base'],
            ['email' => 'kept@example.com', '_website' => 'base'],
            ['email' => 'unknown@example.com', '_website' => 'base'],
        ])];

        $this->dispatcher->expects($this->once())->method('customerDelete')->with(11, true, 1);
        $this->dispatcher->expects($this->never())->method('customer');

        $this->plugin->aroundImportData($entity, function (): bool {
            unset($this->customers[11]);
            return true;
        });
    }

    /**
     * @return void
     */
    public function testOnlyRowsWithTheDeleteActionAreDeletedInACustomImport(): void
    {
        $entity = $this->entity('customer', 'custom');
        $this->givenCustomers([
            21 => ['email' => 'del@example.com', 'store_id' => 1, 'website_id' => 1, 'updated' => false],
            22 => ['email' => 'upd@example.com', 'store_id' => 1, 'website_id' => 1, 'updated' => false],
        ]);
        $this->importData = [(string) json_encode([
            ['email' => 'del@example.com', '_website' => 'base', '_action' => 'delete'],
            ['email' => 'upd@example.com', '_website' => 'base', '_action' => 'update'],
        ])];

        $this->dispatcher->expects($this->once())->method('customerDelete')->with(21, true, 1);
        $this->dispatcher->expects($this->once())->method('customer')->with(22, 1, false);

        $this->plugin->aroundImportData($entity, function (): bool {
            unset($this->customers[21]);
            $this->customers[22]['updated'] = true;
            return true;
        });
    }

    /**
     * @return void
     */
    public function testDeletedDefaultAddressResyncsTheOwnerResettingAbsentFields(): void
    {
        $entity = $this->entity('customer_address', 'delete');
        $this->givenCustomers([
            31 => ['email' => 'a@example.com', 'store_id' => 4, 'website_id' => 1, 'updated' => false],
        ]);
        $this->defaults   = [31 => ['billing' => 300, 'shipping' => 0]];
        $this->importData = [(string) json_encode([
            ['_entity_id' => '300', '_email' => 'a@example.com', '_website' => 'base'],
        ])];

        $this->dispatcher->expects($this->once())->method('customer')->with(31, 4, true);
        $this->dispatcher->expects($this->never())->method('customerDelete');

        $this->plugin->aroundImportData($entity, static fn (): bool => true);
    }

    /**
     * @return void
     */
    public function testNestedImportOfACompositeIsHandledOnce(): void
    {
        $composite = $this->entity('customer_composite', 'add_update');
        $inner     = $this->entity('customer', 'add_update');
        $this->givenCustomers([
            41 => ['email' => 'a@example.com', 'store_id' => 1, 'website_id' => 1, 'updated' => false],
        ]);

        $this->dispatcher->expects($this->once())->method('customer')->with(41, 1, false);

        $this->plugin->aroundImportData($composite, function () use ($inner): bool {
            return (bool) $this->plugin->aroundImportData($inner, function (): bool {
                $this->customers[41]['updated'] = true;
                return true;
            });
        });
    }

    /**
     * @return void
     */
    public function testChangesAreNotQueuedWhenSyncOnUpdateIsOffButDeletionsAre(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isSyncOnUpdateEnabled')->willReturn(false);
        $config->method('getContactDeleteMode')->willReturn(Config::CONTACT_DELETE_MODE_MANUAL);
        $this->config = $config;
        $this->rebuildPlugin();

        $entity = $this->entity('customer', 'custom');
        $this->givenCustomers([
            51 => ['email' => 'del@example.com', 'store_id' => 1, 'website_id' => 1, 'updated' => false],
            52 => ['email' => 'upd@example.com', 'store_id' => 1, 'website_id' => 1, 'updated' => true],
        ]);
        $this->importData = [(string) json_encode([
            ['email' => 'del@example.com', '_website' => 'base', '_action' => 'delete'],
        ])];

        $this->dispatcher->expects($this->once())->method('customerDelete')->with(51, false, 1);
        $this->dispatcher->expects($this->never())->method('customer');

        $this->plugin->aroundImportData($entity, function (): bool {
            unset($this->customers[51]);
            return true;
        });
    }

    /**
     * @return void
     */
    public function testAFailedImportStillSendsWhatItChangedAndRethrows(): void
    {
        $entity = $this->entity('customer', 'add_update');
        $this->givenCustomers([
            61 => ['email' => 'a@example.com', 'store_id' => 1, 'website_id' => 1, 'updated' => false],
        ]);

        $this->dispatcher->expects($this->once())->method('customer')->with(61, 1, false);

        $this->expectException(\RuntimeException::class);
        $this->plugin->aroundImportData($entity, function (): never {
            $this->customers[61]['updated'] = true;
            throw new \RuntimeException('bunch failed');
        });
    }

    /**
     * @return void
     */
    public function testOtherImportsAndInactiveIntegrationAreIgnored(): void
    {
        $this->dispatcher->expects($this->never())->method('customer');
        $this->dispatcher->expects($this->never())->method('customerDelete');

        $this->assertSame('ok', $this->plugin->aroundImportData(
            $this->entity('catalog_product', 'add_update'),
            static fn (): string => 'ok'
        ));

        $dispatcher = $this->createMock(RealtimeSyncDispatcher::class);
        $dispatcher->method('isTracking')->willReturn(false);
        $dispatcher->expects($this->never())->method('customer');
        $this->dispatcher = $dispatcher;
        $this->rebuildPlugin();
        $this->givenCustomers([
            71 => ['email' => 'a@example.com', 'store_id' => 1, 'website_id' => 1, 'updated' => true],
        ]);

        $this->plugin->aroundImportData($this->entity('customer', 'add_update'), static fn (): bool => true);
    }

    /**
     * @return void
     */
    public function testErrorsAreLoggedAndDoNotBreakTheImport(): void
    {
        $entity = $this->createMock(AbstractEntity::class);
        $entity->method('getEntityTypeCode')->willThrowException(new \LogicException('boom'));
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('boom'));

        $this->assertTrue($this->plugin->aroundImportData($entity, static fn (): bool => true));
    }

    /**
     * @return void
     */
    private function rebuildPlugin(): void
    {
        $website = $this->createMock(Website::class);
        $website->method('getCode')->willReturn('base');
        $website->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getWebsites')->willReturn([1 => $website]);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection());
        $resource->method('getTableName')->willReturnArgument(0);

        $this->plugin = new SyncImportedCustomers(
            $this->dispatcher,
            $this->config,
            $this->scopeValidator,
            $resource,
            $storeManager,
            $this->logger
        );
    }
}
