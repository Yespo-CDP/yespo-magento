<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue\Consumer;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\AddressBatchLoader;
use Yespo\Cdp\Model\Contact\BulkSessionTracker;
use Yespo\Cdp\Model\Contact\CustomerMapper;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Contact\FailedContactsExtractor;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Consumer\ContactBulkBatchConsumer;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Yespo\Cdp\Model\Queue\BulkPageCursor;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Customer\Collection as CustomerCollection;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ContactBulkBatchConsumerTest extends TestCase
{
    private BulkPageCursor&MockObject $pageCursor;
    private SerializerInterface&MockObject $serializer;
    private CustomerCollectionFactory&MockObject $customerCollectionFactory;
    private AddressBatchLoader&MockObject $addressBatchLoader;
    private CustomerMapper&MockObject $customerMapper;
    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private DataSyncState&MockObject $dataSyncState;
    private BulkSessionTracker&MockObject $bulkSessionTracker;
    private Publisher&MockObject $publisher;
    private RetryQueue&MockObject $retryQueue;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Logger&MockObject $logger;
    private ContactBulkBatchConsumer $consumer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->pageCursor = $this->createMock(BulkPageCursor::class);
        $this->serializer                = $this->createMock(SerializerInterface::class);
        $this->customerCollectionFactory = $this->createMock(CustomerCollectionFactory::class);
        $this->addressBatchLoader        = $this->createMock(AddressBatchLoader::class);
        $this->customerMapper            = $this->createMock(CustomerMapper::class);
        $this->apiClient                 = $this->createMock(ApiClientInterface::class);
        $this->config                    = $this->createMock(Config::class);
        $this->dataSyncState             = $this->createMock(DataSyncState::class);
        $this->bulkSessionTracker        = $this->createMock(BulkSessionTracker::class);
        $this->publisher                 = $this->createMock(Publisher::class);
        $this->retryQueue                = $this->createMock(RetryQueue::class);
        $this->monitoringLogger          = $this->createMock(MonitoringLogger::class);
        $this->logger                    = $this->createMock(Logger::class);

        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('getContactsRunBatchSize')->willReturn(2000);
        $this->config->method('getCustomFieldIds')->willReturn([]);
        $this->config->method('getSubscriptionGroupNames')->willReturn([]);
        $this->config->method('getEventKeyForNewContacts')->willReturn('');
        $this->config->method('getContactsSynchronized')->willReturn(0);
        $this->config->method('getDataSyncRunId')->willReturn(7);
        $this->addressBatchLoader->method('loadDefaultAddress')->willReturn([]);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);

        $this->consumer = $this->makeConsumer();
    }

    /**
     * @return ContactBulkBatchConsumer
     */
    private function makeConsumer(): ContactBulkBatchConsumer
    {
        return new ContactBulkBatchConsumer(
            $this->serializer,
            $this->customerCollectionFactory,
            $this->addressBatchLoader,
            $this->customerMapper,
            $this->apiClient,
            $this->config,
            $this->dataSyncState,
            $this->bulkSessionTracker,
            $this->publisher,
            $this->retryQueue,
            $this->monitoringLogger,
            $this->logger,
            new FailedContactsExtractor(),
            $this->pageCursor
        );
    }

    /**
     * @param list<Customer&MockObject> $pageCustomers
     * @param int $totalSize
     * @return CustomerCollection&MockObject
     */
    private function makeCollection(array $pageCustomers, int $totalSize = 100000): CustomerCollection&MockObject
    {
        $collection = $this->createMock(CustomerCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('setCurPage')->willReturnSelf();
        $collection->method('getSize')->willReturn($totalSize);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($pageCustomers));
        return $collection;
    }

    /**
     * @return Customer&MockObject
     */
    private function makeCustomer(): Customer&MockObject
    {
        return $this->getMockBuilder(Customer::class)->disableOriginalConstructor()->getMock();
    }

    public function testProcessBatchDoesNothingWhenDataSyncDisabled(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->consumer = $this->makeConsumer();
        $this->customerCollectionFactory->expects($this->never())->method('create');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchDoesNothingWhenBatchNumberMissingOrZero(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 0]);
        $this->customerCollectionFactory->expects($this->never())->method('create');

        $this->consumer->processBatch('{}');
    }

    public function testProcessBatchDoesNothingWhenNoConnectedWebsite(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(null);
        $this->consumer = $this->makeConsumer();
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->customerCollectionFactory->expects($this->never())->method('create');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchMarksAllBatchesDispatchedWhenPageIsEmpty(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 3]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([], 0));

        $this->dataSyncState->expects($this->once())->method('saveProgress')
            ->with(['contacts_all_batches_dispatched' => '1']);
        $this->monitoringLogger->expects($this->never())->method('logInfo');
        $this->apiClient->expects($this->never())->method('contactsBulkUpdate');
        $this->bulkSessionTracker->expects($this->never())->method('create');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":3}');
    }

    public function testProcessBatchSelectsTheAttributesTheMapperReads(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 3]);
        $this->customerMapper->method('getAttributeCodesToSelect')->with(1)
            ->willReturn(['firstname', 'lastname', 'email', 'mobile_phone', 'gender']);

        $collection = $this->createMock(CustomerCollection::class);
        $collection->expects($this->once())->method('addAttributeToSelect')
            ->with(['firstname', 'lastname', 'email', 'mobile_phone', 'gender', 'default_billing', 'default_shipping'])
            ->willReturnSelf();
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getSize')->willReturn(0);
        $this->customerCollectionFactory->method('create')->willReturn($collection);

        $this->consumer->processBatch('{"batch":3}');
    }

    /**
     * @return void
     */
    public function testProcessBatchLimitsTheImportToTheFieldsTheModuleManages(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));
        $this->customerMapper->method('getContactFieldsToUpdate')->with(1)
            ->willReturn(['externalCustomerId', 'email', 'sms']);

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->with([
                'contacts'      => [['externalCustomerId' => '1']],
                'dedupeOn'      => 'externalCustomerId',
                'contactFields' => ['externalCustomerId', 'email', 'sms'],
            ])
            ->willReturn(['asyncSessionId' => 'sess-1']);

        $this->consumer->processBatch('{"batch":2}');
    }

    /**
     * @return void
     */
    public function testProcessBatchPagesAfterTheLastSentCustomerAndStoresTheNewPosition(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2]);
        $this->pageCursor->expects($this->once())->method('contactsAfterId')->with(2, 1, 2000)->willReturn(4000);
        $first = $this->makeCustomer();
        $first->method('getId')->willReturn(4005);
        $last = $this->makeCustomer();
        $last->method('getId')->willReturn(4321);

        $collection = $this->makeCollection([$first, $last]);
        $filters    = [];
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, mixed $condition) use (&$filters, $collection): CustomerCollection {
                $filters[$field] = $condition;
                return $collection;
            }
        );
        $collection->expects($this->once())->method('setCurPage')->with(1)->willReturnSelf();
        $collection->expects($this->never())->method('getSize');
        $this->customerCollectionFactory->method('create')->willReturn($collection);
        $this->apiClient->method('contactsBulkUpdate')->willReturn(['asyncSessionId' => 'sess-1']);

        $this->dataSyncState->expects($this->once())->method('saveProgress')
            ->with(['contacts_next_batch' => '3', 'contacts_last_id' => '4321']);
        $this->dataSyncState->expects($this->once())->method('increment')
            ->with(['contacts_synchronized' => 2, 'contacts_failed' => 0]);

        $this->consumer->processBatch('{"batch":2}');

        $this->assertSame(['gt' => 4000], $filters['entity_id'] ?? null);
    }

    /**
     * @return void
     */
    public function testProcessBatchTakesCustomersOfEveryWebsiteWhenAccountsAreShared(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2]);
        $this->config->method('areCustomersSharedAcrossWebsites')->willReturn(true);
        $this->pageCursor->expects($this->once())->method('contactsAfterId')->with(2, null, 2000)->willReturn(4000);
        $customer = $this->makeCustomer();
        $customer->method('getId')->willReturn(4005);

        $collection = $this->makeCollection([$customer]);
        $filters    = [];
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, mixed $condition) use (&$filters, $collection): CustomerCollection {
                $filters[$field] = $condition;
                return $collection;
            }
        );
        $this->customerCollectionFactory->method('create')->willReturn($collection);
        $this->apiClient->method('contactsBulkUpdate')->willReturn(['asyncSessionId' => 'sess-1']);

        $this->consumer->processBatch('{"batch":2}');

        $this->assertArrayNotHasKey('website_id', $filters);
        $this->assertSame(['gt' => 4000], $filters['entity_id'] ?? null);
    }

    public function testProcessBatchDispatchesNextBatchImmediatelyAfterSuccessfulPost(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2]);
        $customers = [$this->makeCustomer(), $this->makeCustomer()];
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection($customers));

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->willReturn(['asyncSessionId' => 'sess-1']);
        $this->apiClient->expects($this->never())->method('getImportSessionStatus');

        $this->bulkSessionTracker->expects($this->once())->method('create')->with(2, 'sess-1', 2);
        $this->dataSyncState->expects($this->once())->method('saveProgress')
            ->with(['contacts_next_batch' => '3', 'contacts_last_id' => '0']);
        $this->dataSyncState->expects($this->once())->method('increment')
            ->with(['contacts_synchronized' => 2, 'contacts_failed' => 0]);
        $this->logger->expects($this->once())->method('info')
            ->with($this->stringContains('batch #2'));
        $this->monitoringLogger->expects($this->once())->method('logInfo')
            ->with(EventCode::SEND_CONTACTS_BULK_SUCCESS, $this->anything());
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.bulk_batch', ['batch' => 3]);

        $this->consumer->processBatch('{"batch":2}');
    }

    public function testProcessBatchSkipsStaleRunWithoutTouchingTheApi(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2, 'run_id' => 5]);

        $this->logger->expects($this->once())->method('info')->with($this->stringContains('stale'));
        $this->customerCollectionFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('contactsBulkUpdate');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":2,"run_id":5}');
    }

    public function testProcessBatchChainsNextBatchCarryingTheRunId(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2, 'run_id' => 7]);
        $this->customerCollectionFactory->method('create')
            ->willReturn($this->makeCollection([$this->makeCustomer()]));
        $this->apiClient->method('contactsBulkUpdate')->willReturn(['asyncSessionId' => 'sess-1']);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.bulk_batch', ['batch' => 3, 'run_id' => 7]);

        $this->consumer->processBatch('{"batch":2,"run_id":7}');
    }

    public function testProcessBatchAccumulatesSynchronizedOnTopOfPriorBatches(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 3]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));
        $this->apiClient->method('contactsBulkUpdate')->willReturn(['asyncSessionId' => 'sess-1']);

        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('getContactsRunBatchSize')->willReturn(2000);
        $this->config->method('getCustomFieldIds')->willReturn([]);
        $this->config->method('getSubscriptionGroupNames')->willReturn([]);
        $this->config->method('getEventKeyForNewContacts')->willReturn('');
        $this->config->method('getContactsSynchronized')->willReturn(4000);
        $this->consumer = $this->makeConsumer();

        $this->dataSyncState->expects($this->once())->method('saveProgress')
            ->with(['contacts_next_batch' => '4', 'contacts_last_id' => '0']);
        $this->dataSyncState->expects($this->once())->method('increment')
            ->with(['contacts_synchronized' => 1, 'contacts_failed' => 0]);

        $this->consumer->processBatch('{"batch":3}');
    }

    public function testProcessBatchDoesNotPublishNextBatchWhenDisabledBetweenBatches(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));
        $this->apiClient->method('contactsBulkUpdate')->willReturn(['asyncSessionId' => 'sess-1']);

        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturnOnConsecutiveCalls(true, false);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('getContactsRunBatchSize')->willReturn(2000);
        $this->config->method('getCustomFieldIds')->willReturn([]);
        $this->config->method('getSubscriptionGroupNames')->willReturn([]);
        $this->config->method('getEventKeyForNewContacts')->willReturn('');
        $this->consumer = $this->makeConsumer();

        $this->bulkSessionTracker->expects($this->once())->method('create');
        $this->dataSyncState->expects($this->once())->method('saveProgress')
            ->with($this->arrayHasKey('contacts_next_batch'));
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchDefersRetryableFailureInsteadOfRetryingInProcess(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->willThrowException(new ApiException('Rate limited', true, 429));

        $this->retryQueue->expects($this->once())->method('createFirstFailure')
            ->with('yespo.contact.bulk_batch', ['batch' => 1], \Yespo\Cdp\Model\Queue\RetryQueue::PROFILE_BULK);
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->dataSyncState->expects($this->never())->method('save');
        $this->bulkSessionTracker->expects($this->never())->method('create');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchDefersARateLimitedBatchForAtLeastTheRetryAfter(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));
        $this->apiClient->method('contactsBulkUpdate')
            ->willThrowException(new ApiException('Rate limited', true, 429, null, 900));

        $this->retryQueue->expects($this->once())->method('createFirstFailure')
            ->with('yespo.contact.bulk_batch', ['batch' => 1], \Yespo\Cdp\Model\Queue\RetryQueue::PROFILE_BULK, 900);

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchSucceedsOnRedeliveredRetryAndDeletesTheRetryRow(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1, '_retry_id' => 42]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->willReturn(['asyncSessionId' => 'sess-1']);

        $this->retryQueue->expects($this->once())->method('delete')->with(42);
        $this->bulkSessionTracker->expects($this->once())->method('create')->with(1, 'sess-1', 1);
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.bulk_batch', ['batch' => 2]);

        $this->consumer->processBatch('{"batch":1,"_retry_id":42}');
    }

    public function testProcessBatchDefersAgainOnRepeatedRetryableFailureWithoutErroring(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1, '_retry_id' => 42]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->willThrowException(new ApiException('Server error', true, 503));
        $this->retryQueue->expects($this->once())->method('recordAttemptFailure')
            ->with(42, EventCode::SEND_CONTACTS_BULK_FAILED, 'Server error', ['batch' => 1, 'count' => 1], \Yespo\Cdp\Model\Queue\RetryQueue::PROFILE_BULK)
            ->willReturn(false);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":1,"_retry_id":42}');
    }

    public function testProcessBatchFailsOnceRetryQueueReportsAttemptsExhausted(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1, '_retry_id' => 42]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->willThrowException(new ApiException('Server error', true, 503));
        $this->retryQueue->method('recordAttemptFailure')->willReturn(true);

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
        ]);
        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->bulkSessionTracker->expects($this->never())->method('create');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":1,"_retry_id":42}');
    }

    public function testProcessBatchDefersWhenAsyncSessionIdMissingFromResponse(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->willReturn(['errors' => ['some contact was rejected']]);
        $this->serializer->method('serialize')
            ->willReturn('{"errors":["some contact was rejected"]}');

        $this->retryQueue->expects($this->once())->method('createFirstFailure')
            ->with('yespo.contact.bulk_batch', ['batch' => 1], \Yespo\Cdp\Model\Queue\RetryQueue::PROFILE_BULK);
        $this->dataSyncState->expects($this->never())->method('save');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchCountsInlineFailedContactsAndContinues(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $customers = [$this->makeCustomer(), $this->makeCustomer()];
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection($customers));
        $this->config->method('getContactsFailed')->willReturn(10);

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')->willReturn([
            'asyncSessionId' => 'sess-1',
            'failedContacts' => [
                ['channels' => [], 'error' => 'invalid email'],
            ],
        ]);

        $this->bulkSessionTracker->expects($this->once())->method('create')->with(1, 'sess-1', 1);
        $this->dataSyncState->expects($this->once())->method('saveProgress')
            ->with(['contacts_next_batch' => '2', 'contacts_last_id' => '0']);
        $this->dataSyncState->expects($this->once())->method('increment')
            ->with(['contacts_synchronized' => 2, 'contacts_failed' => 1]);
        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.bulk_batch', ['batch' => 2]);

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchNormalizesSingleFailedContactBareObject(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));
        $this->config->method('getContactsFailed')->willReturn(0);

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')->willReturn([
            'asyncSessionId' => 'sess-1',
            'failedContacts' => ['channels' => [], 'error' => 'invalid email'],
        ]);

        $this->bulkSessionTracker->expects($this->once())->method('create')->with(1, 'sess-1', 0);
        $this->dataSyncState->expects($this->once())->method('saveProgress')
            ->with(['contacts_next_batch' => '2', 'contacts_last_id' => '0']);
        $this->dataSyncState->expects($this->once())->method('increment')
            ->with(['contacts_synchronized' => 1, 'contacts_failed' => 1]);

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchHandlesWholeBatchRejectedInlineWithoutThrowing(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $customers = [$this->makeCustomer(), $this->makeCustomer()];
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection($customers));
        $this->config->method('getContactsFailed')->willReturn(0);

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')->willReturn([
            'failedContacts' => [
                ['channels' => [], 'error' => 'invalid email'],
                ['channels' => [], 'error' => 'invalid phone'],
            ],
        ]);

        $this->bulkSessionTracker->expects($this->never())->method('create');
        $this->dataSyncState->expects($this->never())->method('save');
        $this->dataSyncState->expects($this->once())->method('saveProgress')
            ->with(['contacts_next_batch' => '2', 'contacts_last_id' => '0']);
        $this->dataSyncState->expects($this->once())->method('increment')
            ->with(['contacts_synchronized' => 2, 'contacts_failed' => 2]);
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.bulk_batch', ['batch' => 2]);

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchStopsImmediatelyOnHttp400WithoutRetry(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->willThrowException(new ApiException('Bad request', false, 400));

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_HTTP_400,
        ]);
        $this->bulkSessionTracker->expects($this->never())->method('create');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchSetsInvalidKeyErrorTypeOnHttp401WithoutRetry(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->willThrowException(new ApiException('Unauthorized', false, 401));

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
        ]);
        $this->bulkSessionTracker->expects($this->never())->method('create');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":1}');
    }

    /**
     * @return void
     */
    public function testARetriedBatchThatThrowsDropsItsRetryRow(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1, '_retry_id' => 77]);
        $this->customerCollectionFactory->method('create')->willThrowException(new \RuntimeException('boom'));

        $this->retryQueue->expects($this->once())->method('delete')->with(77);
        $this->dataSyncState->expects($this->once())->method('save')
            ->with($this->callback(static fn (array $values): bool =>
                $values['contacts_row_state'] === Config::DATA_SYNC_STATE_ERROR));

        $this->consumer->processBatch('{"batch":1,"_retry_id":77}');
    }

    public function testProcessBatchCatchesUnexpectedExceptionAndSavesErrorState(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->customerCollectionFactory->method('create')->willThrowException(new \RuntimeException('boom'));

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'contacts_row_state' => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'    => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
        ]);
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('contact bulk batch #1 failed'));
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::SEND_CONTACTS_BULK_FAILED, $this->stringContains('boom'), $this->anything());

        $this->consumer->processBatch('{"batch":1}');
    }

    /**
     * @return void
     */
    public function testAnUnreadableBatchMessageIsSkippedWithoutAnException(): void
    {
        $this->serializer->method('unserialize')->willThrowException(new \InvalidArgumentException('Unable to unserialize value.'));
        $this->apiClient->expects($this->never())->method('contactsBulkUpdate');

        $this->consumer->processBatch('not json');
        $this->addToAssertionCount(1);
    }

    /**
     * @return void
     */
    public function testProcessBatchDropsTheRetryRowWhenDataSyncDisabled(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->consumer = $this->makeConsumer();
        $this->serializer->method('unserialize')->willReturn(['batch' => 3, 'run_id' => 1, '_retry_id' => 12]);

        $this->retryQueue->expects($this->once())->method('delete')->with(12);
        $this->customerCollectionFactory->expects($this->never())->method('create');

        $this->consumer->processBatch('{}');
    }

    /**
     * @return void
     */
    public function testProcessBatchIsDeferredWithoutSpendingAnAttemptWhilePausedByConnectionFailures(): void
    {
        $this->config->method('isPausedRaw')->willReturn(true);
        $this->serializer->method('unserialize')->willReturn(['batch' => 3, 'run_id' => 7]);

        $this->retryQueue->expects($this->once())->method('createDeferred')
            ->with('yespo.contact.bulk_batch', ['batch' => 3, 'run_id' => 7]);
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->customerCollectionFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('contactsBulkUpdate');

        $this->consumer->processBatch('{}');
    }

    /**
     * @return void
     */
    public function testARedeliveredBatchKeepsItsLeasedRetryRowWhilePaused(): void
    {
        $this->config->method('isPausedRaw')->willReturn(true);
        $this->serializer->method('unserialize')->willReturn(['batch' => 3, 'run_id' => 7, '_retry_id' => 12]);

        $this->retryQueue->expects($this->never())->method('createDeferred');
        $this->retryQueue->expects($this->never())->method('delete');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->apiClient->expects($this->never())->method('contactsBulkUpdate');

        $this->consumer->processBatch('{}');
    }

    /**
     * @return void
     */
    public function testProcessBatchDoesNotRecordProgressWhenDisconnectedWhileTheRequestWasInFlight(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2, 'run_id' => 7]);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeCustomer()]));

        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isConnectedRaw')->willReturn(false);
        $this->config->method('getDataSyncRunId')->willReturnOnConsecutiveCalls(7, 0);
        $this->config->method('getContactsRunBatchSize')->willReturn(2000);
        $this->config->method('getCustomFieldIds')->willReturn([]);
        $this->config->method('getSubscriptionGroupNames')->willReturn([]);
        $this->config->method('getEventKeyForNewContacts')->willReturn('');
        $this->consumer = $this->makeConsumer();

        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')->willReturn(['asyncSessionId' => 'sess-1']);
        $this->dataSyncState->expects($this->never())->method('saveProgress');
        $this->bulkSessionTracker->expects($this->never())->method('create');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":2,"run_id":7}');
    }

    /**
     * @return void
     */
    public function testProcessBatchSkipsABatchThatWasAlreadyDispatched(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2, '_retry_id' => 31]);

        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('getContactsNextBatch')->willReturn(3);
        $this->config->method('getContactsRunBatchSize')->willReturn(2000);
        $this->config->method('getCustomFieldIds')->willReturn([]);
        $this->config->method('getSubscriptionGroupNames')->willReturn([]);
        $this->config->method('getEventKeyForNewContacts')->willReturn('');
        $this->consumer = $this->makeConsumer();

        $this->customerCollectionFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('contactsBulkUpdate');
        $this->retryQueue->expects($this->once())->method('delete')->with(31);
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":2}');
    }
}
