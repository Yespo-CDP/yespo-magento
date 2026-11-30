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
use Yespo\Cdp\Observer\CustomerAddressSnapshotObserver;
use Magento\Customer\Model\Address;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerAddressSnapshotObserverTest extends TestCase
{
    private AdapterInterface&MockObject $connection;
    private Config&MockObject $config;
    private Logger&MockObject $logger;
    private AddressSnapshotRegistry $snapshots;
    private CustomerAddressSnapshotObserver $observer;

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
        $this->observer  = new CustomerAddressSnapshotObserver($resource, $this->config, $this->snapshots, $this->logger);
    }

    /**
     * @param int|null $id
     * @return Address&MockObject
     */
    private function makeAddress(?int $id): Address&MockObject
    {
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        if ($id !== null) {
            $address->setId($id);
        }
        return $address;
    }

    /**
     * @param Address $address
     * @return Observer&MockObject
     */
    private function makeEvent(Address $address): Observer&MockObject
    {
        $event = $this->createMock(Observer::class);
        $event->method('getData')->with('customer_address')->willReturn($address);
        return $event;
    }

    /**
     * @return void
     */
    public function testStoresTheSavedValuesOfAnExistingAddress(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $stored = ['street' => "Street 1\napt 5", 'city' => 'Kyiv', 'region' => null, 'postcode' => '01001',
            'country_id' => 'UA', 'telephone' => '+380501234567'];
        $this->connection->expects($this->once())->method('fetchRow')->willReturn($stored);
        $address = $this->makeAddress(12);

        $this->observer->execute($this->makeEvent($address));

        $this->assertSame($stored, $this->snapshots->take(12));
        $this->assertNull($this->snapshots->take(12), 'taken once');
    }

    /**
     * @return void
     */
    public function testANewAddressHasNothingToCompareWith(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->connection->expects($this->never())->method('fetchRow');
        $address = $this->makeAddress(null);

        $this->observer->execute($this->makeEvent($address));

        $this->assertNull($this->snapshots->take(0));
    }

    /**
     * @return void
     */
    public function testDoesNothingWhileTheIntegrationIsDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->connection->expects($this->never())->method('fetchRow');

        $this->observer->execute($this->makeEvent($this->makeAddress(12)));
    }

    /**
     * @return void
     */
    public function testAFailureIsLoggedAndNeverBreaksTheSave(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->connection->method('fetchRow')->willThrowException(new \RuntimeException('db gone'));
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('db gone'));

        $this->observer->execute($this->makeEvent($this->makeAddress(12)));
    }
}
