<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\AddressBatchLoader;
use Yespo\Cdp\Model\Contact\BulkSyncService;
use Yespo\Cdp\Model\Contact\CustomerMapper;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Sleeper;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Customer\Collection as CustomerCollection;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BulkSyncServiceTest extends TestCase
{
    private ApiClient&MockObject $apiClient;
    private Config&MockObject $config;
    private CustomerMapper&MockObject $customerMapper;
    private CustomerCollectionFactory&MockObject $customerCollectionFactory;
    private AddressBatchLoader&MockObject $addressBatchLoader;
    private WriterInterface&MockObject $configWriter;
    private TypeListInterface&MockObject $cacheTypeList;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Sleeper&MockObject $sleeper;
    private BulkSyncService $service;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->apiClient                 = $this->createMock(ApiClient::class);
        $this->config                    = $this->createMock(Config::class);
        $this->customerMapper            = $this->createMock(CustomerMapper::class);
        $this->customerCollectionFactory = $this->createMock(CustomerCollectionFactory::class);
        $this->addressBatchLoader        = $this->createMock(AddressBatchLoader::class);
        $this->configWriter              = $this->createMock(WriterInterface::class);
        $this->cacheTypeList             = $this->createMock(TypeListInterface::class);
        $this->monitoringLogger          = $this->createMock(MonitoringLogger::class);
        $this->sleeper                   = $this->createMock(Sleeper::class);

        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );
        $this->config->method('getCustomFieldIds')->willReturn([]);
        $this->config->method('getSubscriptionGroupNames')->willReturn([]);
        $this->config->method('getEventKeyForNewContacts')->willReturn('');
        $this->addressBatchLoader->method('loadDefaultAddress')->willReturn([]);
        $this->config->method('getAddressType')->willReturn(Config::ADDRESS_TYPE_BILLING);

        $this->service = new BulkSyncService(
            $this->apiClient,
            $this->config,
            $this->customerMapper,
            $this->customerCollectionFactory,
            $this->addressBatchLoader,
            $this->configWriter,
            $this->cacheTypeList,
            $this->monitoringLogger,
            $this->sleeper
        );
    }

    /**
     * @param int $size
     * @param int $lastPage
     * @param list<Customer&MockObject> $pageCustomers
     * @return CustomerCollection&MockObject
     */
    private function makeCollection(int $size, int $lastPage, array $pageCustomers = []): CustomerCollection&MockObject
    {
        $collection = $this->createMock(CustomerCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('getSize')->willReturn($size);
        $collection->method('getLastPageNumber')->willReturn($lastPage);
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

    public function testRunReturnsNotConnectedWhenNoActiveConnection(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(null);
        $this->customerCollectionFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('contactsBulkUpdate');

        $result = $this->service->run();

        $this->assertSame(['status' => 'not-connected', 'sessionId' => null, 'total' => 0, 'error' => null], $result);
    }

    public function testRunReturnsEmptyWhenCollectionHasNoCustomers(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $collection = $this->makeCollection(0, 0);
        $this->customerCollectionFactory->method('create')->willReturn($collection);

        $this->apiClient->expects($this->never())->method('contactsBulkUpdate');

        $result = $this->service->run();

        $this->assertSame(['status' => 'empty', 'sessionId' => null, 'total' => 0, 'error' => null], $result);
    }

    public function testRunHappyPathSinglePageSubmitsAndSavesSessionState(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $customers  = [$this->makeCustomer(), $this->makeCustomer(), $this->makeCustomer()];
        $collection = $this->makeCollection(3, 1, $customers);
        $this->customerCollectionFactory->method('create')->willReturn($collection);

        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);
        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->with(['contacts' => array_fill(0, 3, ['externalCustomerId' => '1']), 'dedupeOn' => 'externalCustomerId'])
            ->willReturn(['asyncSessionId' => 'sess-1']);

        $savedPaths = [];
        $this->configWriter->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$savedPaths): void {
                $savedPaths[$path] = $value;
            }
        );
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');
        $loggedInfoCodes = [];
        $this->monitoringLogger->expects($this->exactly(2))->method('logInfo')->willReturnCallback(
            function (string $eventCode) use (&$loggedInfoCodes): void {
                $loggedInfoCodes[] = $eventCode;
            }
        );

        $result = $this->service->run();

        $this->assertSame(['SEND_CONTACTS_BULK_SUCCESS', 'SEND_CONTACTS_BULK_STARTED'], $loggedInfoCodes);
        $this->assertSame(['status' => 'started', 'sessionId' => 'sess-1', 'total' => 3, 'error' => null], $result);
        $this->assertSame('sess-1', $savedPaths['yespo_cdp_contacts/sync/last_bulk_session_id']);
        $this->assertSame(Config::BULK_SYNC_STATUS_RUNNING, $savedPaths['yespo_cdp_contacts/sync/last_bulk_status']);
    }

    public function testRunReportsTotalAsSumAcrossAllPagesNotJustTheLastOne(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $customers  = [$this->makeCustomer(), $this->makeCustomer()];
        $collection = $this->makeCollection(5, 3, $customers);
        $this->customerCollectionFactory->method('create')->willReturn($collection);

        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);
        $this->apiClient->expects($this->exactly(3))->method('contactsBulkUpdate')
            ->willReturn(['asyncSessionId' => 'sess-1']);

        $result = $this->service->run();

        $this->assertSame('started', $result['status']);
        // 2 customers per page mocked × 3 pages - a stale bug reported only the last page's count (2).
        $this->assertSame(6, $result['total']);
    }

    public function testRunReturnsFailedWithExceptionWhenApiCallThrows(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $customers  = [$this->makeCustomer()];
        $collection = $this->makeCollection(1, 1, $customers);
        $this->customerCollectionFactory->method('create')->willReturn($collection);

        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);
        $exception = new ApiException('Unauthorized', false, 401);
        $this->apiClient->method('contactsBulkUpdate')->willThrowException($exception);

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with('SEND_CONTACTS_BULK_FAILED', 'Unauthorized', $this->anything());
        $this->configWriter->expects($this->never())->method('save');

        $result = $this->service->run();

        $this->assertSame('failed', $result['status']);
        $this->assertNull($result['sessionId']);
        $this->assertSame(0, $result['total']);
        $this->assertSame($exception, $result['error']);
    }

    public function testRunUsesBatchSizeOverrideWhenProvided(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->expects($this->never())->method('getContactsBulkBatchSize');
        $collection = $this->makeCollection(0, 0);
        $collection->expects($this->once())->method('setPageSize')->with(500)->willReturnSelf();
        $this->customerCollectionFactory->method('create')->willReturn($collection);

        $this->service->run(500);
    }

    public function testRunCapsBatchSizeOverrideAt2000(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->expects($this->never())->method('getContactsBulkBatchSize');
        $collection = $this->makeCollection(0, 0);
        $collection->expects($this->once())->method('setPageSize')->with(2000)->willReturnSelf();
        $this->customerCollectionFactory->method('create')->willReturn($collection);

        $this->service->run(5000);
    }

    public function testRunPayloadHasOnlyContactsAndDedupeOnKeysWhenOptionalConfigsEmpty(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $customers  = [$this->makeCustomer()];
        $collection = $this->makeCollection(1, 1, $customers);
        $this->customerCollectionFactory->method('create')->willReturn($collection);

        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);
        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->with($this->callback(function (array $payload): bool {
                return array_keys($payload) === ['contacts', 'dedupeOn'];
            }))
            ->willReturn(['asyncSessionId' => 'sess-1']);

        $this->service->run();
    }

    public function testRunPayloadIncludesAllOptionalKeysWhenConfigured(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $this->config->method('getCustomFieldIds')->willReturn([10, 11]);
        $this->config->method('getSubscriptionGroupNames')->willReturn(['VIP', 'Newsletter']);
        $this->config->method('getEventKeyForNewContacts')->willReturn('new_contact_event');

        $this->service = new BulkSyncService(
            $this->apiClient,
            $this->config,
            $this->customerMapper,
            $this->customerCollectionFactory,
            $this->addressBatchLoader,
            $this->configWriter,
            $this->cacheTypeList,
            $this->monitoringLogger,
            $this->sleeper
        );

        $customers  = [$this->makeCustomer()];
        $collection = $this->makeCollection(1, 1, $customers);
        $this->customerCollectionFactory->method('create')->willReturn($collection);

        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);
        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->with([
                'contacts'               => [['externalCustomerId' => '1']],
                'dedupeOn'               => 'externalCustomerId',
                'customFieldsIDs'        => [10, 11],
                'groupNames'             => ['VIP', 'Newsletter'],
                'eventKeyForNewContacts' => 'new_contact_event',
            ])
            ->willReturn(['asyncSessionId' => 'sess-1']);

        $this->service->run();
    }

    public function testRunRetriesRetryableFailureAndSucceedsOnSecondAttempt(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $customers  = [$this->makeCustomer()];
        $collection = $this->makeCollection(1, 1, $customers);
        $this->customerCollectionFactory->method('create')->willReturn($collection);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);

        $this->apiClient->expects($this->exactly(2))->method('contactsBulkUpdate')
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new ApiException('Rate limited', true, 429)),
                ['asyncSessionId' => 'sess-1']
            );
        $this->sleeper->expects($this->once())->method('sleep');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $result = $this->service->run();

        $this->assertSame('started', $result['status']);
        $this->assertSame('sess-1', $result['sessionId']);
    }

    public function testRunStopsAfterRetryBudgetExhaustedOnRetryableFailure(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $customers  = [$this->makeCustomer()];
        $collection = $this->makeCollection(1, 1, $customers);
        $this->customerCollectionFactory->method('create')->willReturn($collection);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);

        $exception = new ApiException('Server error', true, 500);
        $this->apiClient->expects($this->exactly(5))->method('contactsBulkUpdate')->willThrowException($exception);
        $this->sleeper->expects($this->exactly(4))->method('sleep');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with('SEND_CONTACTS_BULK_FAILED', 'Server error', $this->anything());

        $result = $this->service->run();

        $this->assertSame('failed', $result['status']);
        $this->assertSame($exception, $result['error']);
    }

    public function testRunStopsEntireRunOnNonRetryableFailureAndNeverAttemptsLaterPages(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(1);
        $customers  = [$this->makeCustomer()];
        $collection = $this->makeCollection(2, 2, $customers);
        $this->customerCollectionFactory->method('create')->willReturn($collection);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);

        $exception = new ApiException('Bad request', false, 400);
        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')->willThrowException($exception);
        $this->sleeper->expects($this->never())->method('sleep');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with('SEND_CONTACTS_BULK_FAILED', 'Bad request', $this->anything());

        $result = $this->service->run();

        $this->assertSame('failed', $result['status']);
        $this->assertSame($exception, $result['error']);
    }
}
