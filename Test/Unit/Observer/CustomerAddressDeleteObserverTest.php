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
use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RealtimeSyncDispatcher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Yespo\Cdp\Observer\CustomerAddressDeleteObserver;
use Magento\Customer\Model\Address;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerAddressDeleteObserverTest extends TestCase
{
    private Config&MockObject $config;
    private Publisher&MockObject $publisher;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private PendingResyncTracker&MockObject $pendingResyncTracker;
    private AddressSnapshotRegistry $snapshots;
    private CustomerAddressDeleteObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config                = $this->createMock(Config::class);
        $this->config->method('wasDataSyncEverStarted')->willReturn(true);
        $this->publisher             = $this->createMock(Publisher::class);
        $this->logger                = $this->createMock(Logger::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->pendingResyncTracker  = $this->createMock(PendingResyncTracker::class);
        $this->snapshots             = new AddressSnapshotRegistry();

        $this->observer = new CustomerAddressDeleteObserver(
            new RealtimeSyncDispatcher(
                $this->config,
                $this->publisher,
                $this->pendingResyncTracker,
                $this->createMock(PendingDeleteTracker::class),
                $this->createMock(PendingOrderResyncTracker::class)
            ),
            $this->logger,
            $this->websiteScopeValidator,
            $this->snapshots
        );
    }

    /**
     * @param int $id
     * @return Observer&MockObject
     */
    private function makeEvent(int $id): Observer&MockObject
    {
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $address->setId($id);
        $event = $this->createMock(Observer::class);
        $event->method('getData')->with('customer_address')->willReturn($address);
        return $event;
    }

    /**
     * @param bool $dataSync
     * @return void
     */
    private function configure(bool $dataSync = true): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn($dataSync);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->with(2)->willReturn(true);
        $this->snapshots->rememberDeletedDefault(12, ['customer_id' => 7, 'store_id' => 3, 'website_id' => 2]);
    }

    /**
     * @return void
     */
    public function testQueuesASyncThatClearsTheAddressOnceTheDefaultAddressIsDeleted(): void
    {
        $this->configure();

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 7, 'storeId' => 3, 'reset_absent' => true]);

        $this->observer->execute($this->makeEvent(12));
    }

    /**
     * @return void
     */
    public function testIgnoresAnAddressThatWasNotTheTrackedDefault(): void
    {
        $this->configure();

        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeEvent(99));
    }

    /**
     * @return void
     */
    public function testRecordsAPendingResyncWhileDataSyncIsPausedMidImport(): void
    {
        $this->configure(false);
        $this->config->method('isOrdersImportComplete')->willReturn(false);

        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResyncTracker->expects($this->once())->method('record')->with(7, true);

        $this->observer->execute($this->makeEvent(12));
    }

    /**
     * @return void
     */
    public function testSkipsACustomerOfAWebsiteThatIsNotSynced(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(false);
        $this->snapshots->rememberDeletedDefault(12, ['customer_id' => 7, 'store_id' => 3, 'website_id' => 2]);

        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeEvent(12));
    }

    /**
     * @return void
     */
    public function testAPublishFailureIsLoggedAndNeverBreaksTheDelete(): void
    {
        $this->configure();
        $this->publisher->method('publish')->willThrowException(new \RuntimeException('queue down'));
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('queue down'));

        $this->observer->execute($this->makeEvent(12));
    }
}
