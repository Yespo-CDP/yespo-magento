<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\AddressSnapshotRegistry;
use Yespo\Cdp\Observer\CustomerAddressDeleteSnapshotObserver;
use Magento\Customer\Model\Address;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerAddressDeleteSnapshotObserverTest extends TestCase
{
    private const CUSTOMER_ROW = [
        'entity_id' => '7', 'store_id' => '3', 'website_id' => '2', 'default_billing' => '12', 'default_shipping' => '13',
    ];

    private AdapterInterface&MockObject $connection;
    private Config&MockObject $config;
    private Logger&MockObject $logger;
    private AddressSnapshotRegistry $snapshots;
    private CustomerAddressDeleteSnapshotObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $select           = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $this->config = $this->createMock(Config::class);
        $this->logger = $this->createMock(Logger::class);

        $this->snapshots = new AddressSnapshotRegistry();
        $this->observer  = new CustomerAddressDeleteSnapshotObserver($resource, $this->config, $this->snapshots, $this->logger);
    }

    /**
     * @param int $id
     * @param int $customerId
     * @return Observer&MockObject
     */
    private function makeEvent(int $id, int $customerId = 7): Observer&MockObject
    {
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $address->setId($id);
        $address->setData('parent_id', (string) $customerId);
        $event = $this->createMock(Observer::class);
        $event->method('getData')->with('customer_address')->willReturn($address);
        return $event;
    }

    /**
     * @param bool $syncAddress
     * @return void
     */
    private function configure(bool $syncAddress = true): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn($syncAddress);
    }

    /**
     * @return void
     */
    public function testRemembersTheCustomerWhenTheTrackedDefaultAddressIsDeleted(): void
    {
        $this->configure();
        $this->connection->method('fetchRow')->willReturn(self::CUSTOMER_ROW);

        $this->observer->execute($this->makeEvent(12));

        $this->assertSame(['customer_id' => 7, 'store_id' => 3, 'website_id' => 2], $this->snapshots->takeDeletedDefault(12));
        $this->assertNull($this->snapshots->takeDeletedDefault(12), 'taken once');
    }

    /**
     * @return void
     */
    public function testRemembersTheDefaultShippingAddressToo(): void
    {
        $this->configure();
        $this->connection->method('fetchRow')->willReturn(self::CUSTOMER_ROW);

        $this->observer->execute($this->makeEvent(12));
        $this->observer->execute($this->makeEvent(13));

        $this->assertNotNull($this->snapshots->takeDeletedDefault(12));
        $this->assertNotNull($this->snapshots->takeDeletedDefault(13));
    }

    /**
     * @return void
     */
    public function testIgnoresAnAddressThatIsNotTheDefault(): void
    {
        $this->configure();
        $this->connection->method('fetchRow')->willReturn(self::CUSTOMER_ROW);

        $this->observer->execute($this->makeEvent(99));

        $this->assertNull($this->snapshots->takeDeletedDefault(99));
    }

    /**
     * @return void
     */
    public function testTracksTheDefaultAddressWhenOnlyThePhoneIsReadFromIt(): void
    {
        $this->configure(false);
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getPhoneAttributeCode')->willReturn('');
        $this->connection->method('fetchRow')->willReturn(self::CUSTOMER_ROW);

        $this->observer->execute($this->makeEvent(12));

        $this->assertNotNull($this->snapshots->takeDeletedDefault(12));
    }

    /**
     * @return void
     */
    public function testIgnoresTheDeleteWhenNoSyncedDataComesFromTheAddress(): void
    {
        $this->configure(false);
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getPhoneAttributeCode')->willReturn('mobile_phone');
        $this->connection->method('fetchRow')->willReturn(self::CUSTOMER_ROW);

        $this->observer->execute($this->makeEvent(12));

        $this->assertNull($this->snapshots->takeDeletedDefault(12));
    }

    /**
     * @return void
     */
    public function testDoesNothingWhenSyncOnUpdateIsOff(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(false);
        $this->connection->expects($this->never())->method('fetchRow');

        $this->observer->execute($this->makeEvent(12));
    }

    /**
     * @return void
     */
    public function testAFailureIsLoggedAndNeverBreaksTheDelete(): void
    {
        $this->configure();
        $this->connection->method('fetchRow')->willThrowException(new \RuntimeException('db gone'));
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('db gone'));

        $this->observer->execute($this->makeEvent(12));
    }
}
