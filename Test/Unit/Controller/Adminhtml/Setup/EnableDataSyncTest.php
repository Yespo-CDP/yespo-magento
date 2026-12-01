<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\EnableDataSync;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Contact\BulkSessionTracker;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Session;
use Magento\Customer\Model\ResourceModel\Customer\Collection as CustomerCollection;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class EnableDataSyncTest extends TestCase
{
    private const RUN_ID = 9;

    private JsonFactory&MockObject $resultJsonFactory;
    private Config&MockObject $config;
    private DataSyncState&MockObject $dataSyncState;
    private CustomerCollectionFactory&MockObject $customerCollectionFactory;
    private OrderCollectionFactory&MockObject $orderCollectionFactory;
    private StoreManagerInterface&MockObject $storeManager;
    private Publisher&MockObject $publisher;
    private MonitoringLogger&MockObject $monitoringLogger;
    private PendingResyncTracker&MockObject $pendingResyncTracker;
    private StateWriter&MockObject $stateWriter;
    private PendingOrderResyncTracker&MockObject $pendingOrderResyncTracker;
    private LockManagerInterface&MockObject $lockManager;
    private BulkSessionTracker&MockObject $bulkSessionTracker;
    private EnableDataSync $controller;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->resultJsonFactory        = $this->createMock(JsonFactory::class);
        $this->config                    = $this->createMock(Config::class);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $this->config->method('getOrdersBulkBatchSize')->willReturn(1000);
        $this->config->method('wasDataSyncEverStartedRaw')->willReturn(true);
        $this->dataSyncState             = $this->createMock(DataSyncState::class);
        $this->customerCollectionFactory = $this->createMock(CustomerCollectionFactory::class);
        $this->orderCollectionFactory    = $this->createMock(OrderCollectionFactory::class);
        $this->storeManager              = $this->createMock(StoreManagerInterface::class);
        $this->publisher                 = $this->createMock(Publisher::class);
        $this->monitoringLogger          = $this->createMock(MonitoringLogger::class);
        $this->pendingResyncTracker      = $this->createMock(PendingResyncTracker::class);
        $this->stateWriter               = $this->createMock(StateWriter::class);
        $this->pendingOrderResyncTracker = $this->createMock(PendingOrderResyncTracker::class);
        $this->lockManager               = $this->createMock(LockManagerInterface::class);
        $this->bulkSessionTracker        = $this->createMock(BulkSessionTracker::class);

        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );
        $this->pendingResyncTracker->method('getAll')->willReturn([]);
        $this->pendingOrderResyncTracker->method('getAll')->willReturn([]);
        $this->lockManager->method('lock')->willReturn(true);
        $this->dataSyncState->method('startNewRun')->willReturn(self::RUN_ID);

        $website = $this->getMockBuilder(Website::class)->disableOriginalConstructor()->getMock();
        $website->method('getStoreIds')->willReturn([1]);
        $this->storeManager->method('getWebsite')->willReturn($website);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeOrderCollection(0));

        $this->rebuildController();
    }

    /**
     * @return void
     */
    private function rebuildController(): void
    {
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getSession')->willReturn($this->createMock(Session::class));
        $context->method('getMessageManager')->willReturn($this->createMock(ManagerInterface::class));

        $this->controller = new EnableDataSync(
            $context,
            $this->resultJsonFactory,
            $this->config,
            $this->dataSyncState,
            $this->customerCollectionFactory,
            $this->orderCollectionFactory,
            $this->storeManager,
            $this->publisher,
            $this->monitoringLogger,
            $this->pendingResyncTracker,
            $this->pendingOrderResyncTracker,
            $this->lockManager,
            $this->stateWriter,
            $this->bulkSessionTracker
        );
    }

    /**
     * @return Json&MockObject
     */
    private function makeJson(): Json&MockObject
    {
        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnSelf();
        $this->resultJsonFactory->method('create')->willReturn($json);
        return $json;
    }

    /**
     * @param int $size
     * @return CustomerCollection&MockObject
     */
    private function makeCollection(int $size): CustomerCollection&MockObject
    {
        $collection = $this->createMock(CustomerCollection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getSize')->willReturn($size);
        return $collection;
    }

    /**
     * @param int $size
     * @return OrderCollection&MockObject
     */
    private function makeOrderCollection(int $size): OrderCollection&MockObject
    {
        $collection = $this->createMock(OrderCollection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getSize')->willReturn($size);
        return $collection;
    }

    public function testExecuteReturnsErrorWhenApiKeyEmpty(): void
    {
        $json = $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(false);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $json->expects($this->once())->method('setData')
            ->with(['success' => false, 'error' => 'Connect the integration first.']);

        $this->controller->execute();
    }

    public function testExecuteReturnsErrorWhenIntegrationNotEnabled(): void
    {
        $json = $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(false);
        $this->dataSyncState->expects($this->never())->method('save');

        $json->expects($this->once())->method('setData')
            ->with(['success' => false, 'error' => 'Connect the integration first.']);

        $this->controller->execute();
    }

    /**
     * @param string $reason
     * @param string $text
     * @return void
     * @dataProvider pausedReasonProvider
     */
    #[DataProvider('pausedReasonProvider')]
    public function testExecuteExplainsWhyAPausedIntegrationCannotStartDataSync(string $reason, string $text): void
    {
        $json = $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(false);
        $this->config->method('getDisabledReasonRaw')->willReturn($reason);
        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $json->expects($this->once())->method('setData')->with(['success' => false, 'error' => $text]);

        $this->controller->execute();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pausedReasonProvider(): array
    {
        return [
            'invalid key' => [
                Config::DISABLED_REASON_INVALID_KEY,
                'Invalid API key. Disable integration and try again using a valid API key with Full access '
                . 'permissions. The configuration will restart, but any data already transferred will not be lost.',
            ],
            'connection failures' => [
                Config::DISABLED_REASON_CONNECTION_FAILURE,
                'Data transfer is paused: the Yespo API cannot be reached. It will resume automatically once the '
                . 'connection is restored. Data already transferred will not be lost.',
            ],
        ];
    }

    public function testExecuteReturnsErrorWhenNoConnectedWebsite(): void
    {
        $json = $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(null);
        $this->dataSyncState->expects($this->never())->method('save');

        $json->expects($this->once())->method('setData')
            ->with(['success' => false, 'error' => 'Connect the integration first.']);

        $this->controller->execute();
    }

    public function testExecuteIsIdempotentWhenAlreadyEnabled(): void
    {
        $json = $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->dataSyncState->method('getSnapshot')->willReturn(['dataSyncEnabled' => true]);
        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $json->expects($this->once())->method('setData')
            ->with(['success' => true, 'dataSyncEnabled' => true]);

        $this->controller->execute();
    }

    public function testExecuteReturnsErrorWhenAnotherRequestHoldsTheLock(): void
    {
        $json = $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);

        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(false);
        $this->lockManager->expects($this->never())->method('unlock');
        $this->rebuildController();

        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $json->expects($this->once())->method('setData')->with([
            'success' => false,
            'error'   => 'Data sync is already being updated. Please refresh the page in a moment.',
        ]);

        $this->controller->execute();
    }

    public function testExecuteIsIdempotentWhenAnotherRequestEnabledItUnderTheLock(): void
    {
        $json = $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturnOnConsecutiveCalls(false, true);
        $this->dataSyncState->method('getSnapshot')->willReturn(['dataSyncEnabled' => true]);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');
        $this->lockManager->expects($this->once())->method('unlock')->with('yespo_cdp_data_sync');

        $json->expects($this->once())->method('setData')
            ->with(['success' => true, 'dataSyncEnabled' => true]);

        $this->controller->execute();
    }

    public function testExecuteWritesNothingWhenDisconnectFinishedWhileWaitingForTheLock(): void
    {
        $json = $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturnOnConsecutiveCalls(true, false, false);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');
        $this->lockManager->expects($this->once())->method('unlock')->with('yespo_cdp_data_sync');

        $json->expects($this->once())->method('setData')
            ->with(['success' => false, 'error' => 'Connect the integration first.']);

        $this->controller->execute();
    }

    public function testExecuteResetsCountersAndStartsFromBatch1WhenPreviousImportWasComplete(): void
    {
        $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn(true);
        $this->config->method('getContactsNextBatch')->willReturn(1);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection(50));
        $this->orderCollectionFactory = $this->createMock(OrderCollectionFactory::class);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeOrderCollection(20));
        $this->dataSyncState->method('getSnapshot')->willReturn(['dataSyncEnabled' => true]);
        $this->rebuildController();

        $saves = [];
        $this->dataSyncState->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (array $values) use (&$saves): void {
                $saves[] = $values;
            }
        );

        $this->pendingResyncTracker->expects($this->once())->method('clear');
        $this->pendingResyncTracker->expects($this->never())->method('getAll');
        $this->pendingOrderResyncTracker->expects($this->once())->method('clear');
        $this->pendingOrderResyncTracker->expects($this->never())->method('getAll');

        $published = [];
        $this->publisher->expects($this->exactly(2))->method('publish')->willReturnCallback(
            function (string $topic, array $payload) use (&$published): void {
                $published[] = [$topic, $payload];
            }
        );
        $this->stateWriter->expects($this->once())->method('cleanConfigCache');

        $loggedInfoCodes = [];
        $this->monitoringLogger->expects($this->exactly(2))->method('logInfo')->willReturnCallback(
            function (string $eventCode) use (&$loggedInfoCodes): void {
                $loggedInfoCodes[] = $eventCode;
            }
        );
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->controller->execute();

        $this->assertSame([EventCode::SEND_CONTACTS_BULK_STARTED, EventCode::DATA_SYNC_ENABLED], $loggedInfoCodes);
        $this->assertSame([
            ['yespo.pending.resync', []],
            ['yespo.contact.bulk_batch', ['batch' => 1, 'run_id' => self::RUN_ID]],
        ], $published);
        $this->assertSame([
            'contacts_synchronized'           => 0,
            'contacts_success'                => 0,
            'contacts_failed'                 => 0,
            'contacts_next_batch'             => 1,
            'contacts_last_id'                => '',
            'contacts_import_complete'        => false,
            'contacts_all_batches_dispatched' => false,
            'contacts_run_batch_size'         => '',
            'contacts_row_state'              => Config::DATA_SYNC_STATE_DEFAULT,
            'orders_synchronized'              => 0,
            'orders_success'                   => 0,
            'orders_failed'                    => 0,
            'orders_next_batch'                => 1,
            'orders_last_id'                   => '',
            'orders_import_complete'           => false,
            'orders_all_batches_dispatched'    => false,
            'orders_run_batch_size'            => '',
            'orders_row_state'                 => Config::DATA_SYNC_STATE_DEFAULT,
            'contacts_error_type'              => Config::CONTACTS_ERROR_TYPE_NONE,
            'orders_error_type'                => Config::CONTACTS_ERROR_TYPE_NONE,
        ], $saves[0]);
        $this->assertSame([
            'data_sync_enabled'      => true,
            'data_sync_ever_started' => true,
            'data_sync_state'        => Config::DATA_SYNC_STATE_LOADING,
            'contacts_total'      => 50,
            'orders_total'        => 20,
            'contacts_run_batch_size' => 2000,
            'orders_run_batch_size'   => 1000,
            'contacts_row_state'  => Config::DATA_SYNC_STATE_LOADING,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
        ], $saves[1]);
    }

    /**
     * @return void
     */
    public function testExecuteResetsProgressLeftByAnEarlierConnectionOnTheFirstStart(): void
    {
        $this->makeJson();
        $this->config = $this->createMock(Config::class);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $this->config->method('getOrdersBulkBatchSize')->willReturn(1000);
        $this->config->method('wasDataSyncEverStartedRaw')->willReturn(false);
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(false);
        $this->config->method('getContactsNextBatch')->willReturn(1);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection(50));
        $this->dataSyncState->method('getSnapshot')->willReturn(['dataSyncEnabled' => true]);
        $this->rebuildController();

        $saves = [];
        $this->dataSyncState->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (array $values) use (&$saves): void {
                $saves[] = $values;
            }
        );
        $this->bulkSessionTracker->expects($this->once())->method('clear');
        $this->pendingResyncTracker->expects($this->once())->method('clear');
        $this->pendingOrderResyncTracker->expects($this->once())->method('clear');

        $published = [];
        $this->publisher->method('publish')->willReturnCallback(
            function (string $topic, array $payload) use (&$published): void {
                $published[] = [$topic, $payload];
            }
        );

        $this->controller->execute();

        $this->assertSame(1, $saves[0]['contacts_next_batch']);
        $this->assertSame('', $saves[0]['contacts_last_id']);
        $this->assertSame(0, $saves[0]['contacts_synchronized']);
        $this->assertSame(['yespo.contact.bulk_batch', ['batch' => 1, 'run_id' => self::RUN_ID]], $published[1]);
    }

    public function testExecuteResumesFromNextBatchWhenPreviousImportWasIncomplete(): void
    {
        $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(false);
        $this->config->method('getContactsNextBatch')->willReturn(4);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection(50));
        $this->dataSyncState->method('getSnapshot')->willReturn(['dataSyncEnabled' => true]);

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'data_sync_enabled'      => true,
            'data_sync_ever_started' => true,
            'data_sync_state'        => Config::DATA_SYNC_STATE_LOADING,
            'contacts_total'      => 50,
            'orders_total'        => 0,
            'contacts_run_batch_size' => 2000,
            'orders_run_batch_size'   => 1000,
            'contacts_row_state'  => Config::DATA_SYNC_STATE_LOADING,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
        ]);

        $this->pendingResyncTracker->expects($this->never())->method('clear');

        $published = [];
        $this->publisher->expects($this->exactly(2))->method('publish')->willReturnCallback(
            function (string $topic, array $payload) use (&$published): void {
                $published[] = [$topic, $payload];
            }
        );

        $this->controller->execute();

        $this->assertSame([
            ['yespo.pending.resync', []],
            ['yespo.contact.bulk_batch', ['batch' => 4, 'run_id' => self::RUN_ID]],
        ], $published);
    }

    /**
     * @return void
     */
    public function testExecuteResumesOrderImportDirectlyWhenContactsAlreadyCompleteButOrdersAreNot(): void
    {
        $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn(false);
        $this->config->method('getOrdersNextBatch')->willReturn(7);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection(50));
        $this->orderCollectionFactory = $this->createMock(OrderCollectionFactory::class);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeOrderCollection(30));
        $this->dataSyncState->method('getSnapshot')->willReturn(['dataSyncEnabled' => true]);
        $this->rebuildController();

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'data_sync_enabled'      => true,
            'data_sync_ever_started' => true,
            'data_sync_state'        => Config::DATA_SYNC_STATE_LOADING,
            'contacts_total'      => 50,
            'orders_total'        => 30,
            'contacts_run_batch_size' => 2000,
            'orders_run_batch_size'   => 1000,
            'orders_row_state'    => Config::DATA_SYNC_STATE_LOADING,
            'orders_error_type'   => Config::CONTACTS_ERROR_TYPE_NONE,
        ]);

        $this->pendingResyncTracker->expects($this->never())->method('clear');

        $published = [];
        $this->publisher->expects($this->exactly(2))->method('publish')->willReturnCallback(
            function (string $topic, array $payload) use (&$published): void {
                $published[] = [$topic, $payload];
            }
        );

        $loggedInfoCodes = [];
        $this->monitoringLogger->expects($this->exactly(2))->method('logInfo')->willReturnCallback(
            function (string $eventCode) use (&$loggedInfoCodes): void {
                $loggedInfoCodes[] = $eventCode;
            }
        );

        $this->controller->execute();

        $this->assertSame([EventCode::SEND_ORDERS_BULK_STARTED, EventCode::DATA_SYNC_ENABLED], $loggedInfoCodes);
        $this->assertSame([
            ['yespo.pending.resync', []],
            ['yespo.order.bulk_batch', ['batch' => 7, 'run_id' => self::RUN_ID]],
        ], $published);
    }

    /**
     * @return void
     */
    public function testExecuteQueuesThePendingReplayInsteadOfPublishingEachRecord(): void
    {
        $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(false);
        $this->config->method('getContactsNextBatch')->willReturn(4);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection(50));
        $this->dataSyncState->method('getSnapshot')->willReturn(['dataSyncEnabled' => true]);

        $this->pendingResyncTracker = $this->createMock(PendingResyncTracker::class);
        $this->pendingResyncTracker->expects($this->never())->method('getAll');
        $this->pendingResyncTracker->expects($this->never())->method('delete');
        $this->pendingOrderResyncTracker = $this->createMock(PendingOrderResyncTracker::class);
        $this->pendingOrderResyncTracker->expects($this->never())->method('getAll');
        $this->rebuildController();

        $published = [];
        $this->publisher->expects($this->exactly(2))->method('publish')->willReturnCallback(
            function (string $topic, array $payload) use (&$published): void {
                $published[] = [$topic, $payload];
            }
        );

        $this->controller->execute();

        $this->assertContains(['yespo.pending.resync', []], $published);
    }

    /**
     * @return void
     */
    public function testExecuteClearsPendingChangesButKeepsPendingDeletesWhenPreviousImportWasComplete(): void
    {
        $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn(true);
        $this->config->method('getContactsNextBatch')->willReturn(1);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection(50));
        $this->dataSyncState->method('getSnapshot')->willReturn(['dataSyncEnabled' => true]);

        $this->pendingResyncTracker = $this->createMock(PendingResyncTracker::class);
        $this->pendingResyncTracker->expects($this->once())->method('clear');
        $this->pendingResyncTracker->expects($this->never())->method('getAll');
        $this->pendingOrderResyncTracker = $this->createMock(PendingOrderResyncTracker::class);
        $this->pendingOrderResyncTracker->expects($this->once())->method('clear');
        $this->pendingOrderResyncTracker->expects($this->never())->method('getAll');
        $this->rebuildController();

        $published = [];
        $this->publisher->expects($this->exactly(2))->method('publish')->willReturnCallback(
            function (string $topic, array $payload) use (&$published): void {
                $published[] = [$topic, $payload];
            }
        );

        $this->controller->execute();

        $this->assertSame([
            ['yespo.pending.resync', []],
            ['yespo.contact.bulk_batch', ['batch' => 1, 'run_id' => self::RUN_ID]],
        ], $published);
    }

    /**
     * @return void
     */
    public function testExecuteLeavesARetryableErrorWhenTheFirstBatchCannotBeQueued(): void
    {
        $json = $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(false);
        $this->config->method('getContactsNextBatch')->willReturn(4);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection(50));
        $this->dataSyncState->method('getSnapshot')->willReturn(['dataSyncEnabled' => true, 'sectionState' => 'error']);
        $this->publisher->method('publish')->willThrowException(new \RuntimeException('Broker unavailable'));

        $this->dataSyncState->expects($this->once())->method('markRowFailed')->with('contacts');
        $json->expects($this->once())->method('setData')->with([
            'dataSyncEnabled' => true,
            'sectionState'    => 'error',
            'success'         => false,
            'error'           => 'Could not enable Data sync. Please try again.',
        ]);

        $this->controller->execute();
    }

    /**
     * @return void
     */
    public function testExecuteLogsDataSyncFailedAndReturnsErrorWhenEnablingThrows(): void
    {
        $json = $this->makeJson();
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn(true);
        $this->config->method('getContactsNextBatch')->willReturn(1);
        $this->customerCollectionFactory->method('create')->willThrowException(new \RuntimeException('DB gone'));

        $this->publisher->expects($this->never())->method('publish');
        $this->monitoringLogger->expects($this->never())->method('logInfo');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::DATA_SYNC_FAILED, $this->stringContains('DB gone'), $this->anything());

        $json->expects($this->once())->method('setData')
            ->with(['success' => false, 'error' => 'Could not enable Data sync. Please try again.']);

        $this->controller->execute();
    }
}
