<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Contact\AddressBatchLoader;
use Yespo\Cdp\Model\Contact\BulkSyncService;
use Yespo\Cdp\Model\Contact\CustomerMapper;
use Yespo\Cdp\Model\Contact\FailedContactsExtractor;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Sleeper;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Customer\Collection as CustomerCollection;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BulkSyncServiceTest extends TestCase
{
    private const CONTACT_FIELDS = ['externalCustomerId', 'firstName', 'email'];

    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private CustomerMapper&MockObject $customerMapper;
    private CustomerCollectionFactory&MockObject $customerCollectionFactory;
    private AddressBatchLoader&MockObject $addressBatchLoader;
    private StateWriter&MockObject $stateWriter;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Sleeper&MockObject $sleeper;
    private BulkSyncService $service;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->apiClient                 = $this->createMock(ApiClientInterface::class);
        $this->config                    = $this->createMock(Config::class);
        $this->customerMapper            = $this->createMock(CustomerMapper::class);
        $this->customerMapper->method('getContactFieldsToUpdate')->with(1)->willReturn(self::CONTACT_FIELDS);
        $this->customerCollectionFactory = $this->createMock(CustomerCollectionFactory::class);
        $this->addressBatchLoader        = $this->createMock(AddressBatchLoader::class);
        $this->stateWriter              = $this->createMock(StateWriter::class);
        $this->monitoringLogger          = $this->createMock(MonitoringLogger::class);
        $this->sleeper                   = $this->createMock(Sleeper::class);

        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getCustomFieldIds')->willReturn([]);
        $this->config->method('getSubscriptionGroupNames')->willReturn([]);
        $this->config->method('getEventKeyForNewContacts')->willReturn('');
        $this->addressBatchLoader->method('loadDefaultAddress')->willReturn([]);

        $this->service = new BulkSyncService(
            $this->apiClient,
            $this->config,
            $this->customerMapper,
            $this->customerCollectionFactory,
            $this->addressBatchLoader,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->sleeper,
            new FailedContactsExtractor()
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

    /**
     * @return void
     */
    public function testRunSendsNothingWhileTheAdminImportIsRunning(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getDataSyncStateRaw')->willReturn(Config::DATA_SYNC_STATE_LOADING);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->customerCollectionFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('contactsBulkUpdate');

        $this->assertSame('import-running', $this->service->run()['status']);
    }

    /**
     * @return void
     */
    public function testRunSendsNothingWhileTheIntegrationIsPaused(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('isPausedRaw')->willReturn(true);
        $this->customerCollectionFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('contactsBulkUpdate');

        $this->assertSame('paused', $this->service->run()['status']);
    }

    /**
     * @return void
     */
    public function testRunSendsNothingBeforeDataSyncIsEnabled(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getConnectedWebsiteId')->willReturn(1);
        $config->method('isDataSyncEnabledRaw')->willReturn(false);
        $service = new BulkSyncService(
            $this->apiClient,
            $config,
            $this->customerMapper,
            $this->customerCollectionFactory,
            $this->addressBatchLoader,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->sleeper,
            new FailedContactsExtractor()
        );
        $this->customerCollectionFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('contactsBulkUpdate');

        $this->assertSame('sync-disabled', $service->run()['status']);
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

    public function testRunSelectsTheAttributesTheMapperReads(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $this->customerMapper->method('getAttributeCodesToSelect')->with(1)
            ->willReturn(['firstname', 'lastname', 'email', 'mobile_phone']);

        $collection = $this->createMock(CustomerCollection::class);
        $collection->expects($this->once())->method('addAttributeToSelect')
            ->with(['firstname', 'lastname', 'email', 'mobile_phone', 'default_billing', 'default_shipping'])
            ->willReturnSelf();
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('getSize')->willReturn(0);
        $this->customerCollectionFactory->method('create')->willReturn($collection);

        $this->assertSame('empty', $this->service->run()['status']);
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
            ->with([
                'contacts'      => array_fill(0, 3, ['externalCustomerId' => '1']),
                'dedupeOn'      => 'externalCustomerId',
                'contactFields' => self::CONTACT_FIELDS,
            ])
            ->willReturn(['asyncSessionId' => 'sess-1']);

        $savedPaths = [];
        $this->stateWriter->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$savedPaths): void {
                $savedPaths[$path] = $value;
            }
        );
        $loggedInfoCodes = [];
        $this->monitoringLogger->expects($this->exactly(2))->method('logInfo')->willReturnCallback(
            function (string $eventCode) use (&$loggedInfoCodes): void {
                $loggedInfoCodes[] = $eventCode;
            }
        );

        $result = $this->service->run();

        $this->assertSame(['SEND_CONTACTS_BULK_SUCCESS', 'SEND_CONTACTS_BULK_STARTED'], $loggedInfoCodes);
        $this->assertSame(
            ['status' => 'started', 'sessionId' => 'sess-1', 'total' => 3, 'rejected' => 0, 'stoppedAtPage' => null, 'error' => null],
            $result
        );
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
        $this->stateWriter->expects($this->never())->method('save');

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
                return array_keys($payload) === ['contacts', 'dedupeOn', 'contactFields'];
            }))
            ->willReturn(['asyncSessionId' => 'sess-1']);

        $this->service->run();
    }

    public function testRunPayloadIncludesAllOptionalKeysWhenConfigured(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getCustomFieldIds')->willReturn([10, 11]);
        $this->config->method('getSubscriptionGroupNames')->willReturn(['VIP', 'Newsletter']);
        $this->config->method('getEventKeyForNewContacts')->willReturn('new_contact_event');

        $this->service = new BulkSyncService(
            $this->apiClient,
            $this->config,
            $this->customerMapper,
            $this->customerCollectionFactory,
            $this->addressBatchLoader,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->sleeper,
            new FailedContactsExtractor()
        );

        $customers  = [$this->makeCustomer()];
        $collection = $this->makeCollection(1, 1, $customers);
        $this->customerCollectionFactory->method('create')->willReturn($collection);

        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);
        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')
            ->with([
                'contacts'               => [['externalCustomerId' => '1']],
                'dedupeOn'               => 'externalCustomerId',
                'contactFields'          => self::CONTACT_FIELDS,
                'customFieldsIDs'        => [10, 11],
                'groupNames'             => ['VIP', 'Newsletter'],
                'eventKeyForNewContacts' => 'new_contact_event',
            ])
            ->willReturn(['asyncSessionId' => 'sess-1']);

        $this->service->run();
    }

    public function testRunWaitsForTheRetryAfterUpToOneMinute(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $this->customerCollectionFactory->method('create')->willReturn($this->makeCollection(1, 1, [$this->makeCustomer()]));
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);
        $this->apiClient->method('contactsBulkUpdate')->willReturnOnConsecutiveCalls(
            $this->throwException(new ApiException('Rate limited', true, 429, null, 20)),
            $this->throwException(new ApiException('Rate limited', true, 429, null, 1000)),
            $this->throwException(new ApiException('Server error', true, 503)),
            ['asyncSessionId' => 'sess-1']
        );

        $waits = [];
        $this->sleeper->method('sleep')->willReturnCallback(function (int $seconds) use (&$waits): void {
            $waits[] = $seconds;
        });

        $this->assertSame('started', $this->service->run()['status']);
        $this->assertSame([20, 60, 3], $waits);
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

    /**
     * @return void
     */
    public function testRunReportsThePageItStoppedAtAfterEarlierPagesWentThrough(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(1);
        $collection = $this->makeCollection(3, 3, [$this->makeCustomer()]);
        $this->customerCollectionFactory->method('create')->willReturn($collection);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);

        $exception = new ApiException('Bad request', false, 400);
        $calls     = 0;
        $this->apiClient->method('contactsBulkUpdate')->willReturnCallback(
            function () use (&$calls, $exception): array {
                if (++$calls === 1) {
                    return ['asyncSessionId' => 'sess-1'];
                }
                throw $exception;
            }
        );

        $result = $this->service->run();

        $this->assertSame(2, $calls, 'page 3 must not be attempted');
        $this->assertSame('started', $result['status']);
        $this->assertSame('sess-1', $result['sessionId']);
        $this->assertSame(1, $result['total']);
        $this->assertSame(2, $result['stoppedAtPage'] ?? null);
        $this->assertSame($exception, $result['error']);
    }

    /**
     * @param int $customers
     * @return void
     */
    private function onePageOf(int $customers): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2000);
        $collection = $this->makeCollection($customers, 1, array_map(fn (): Customer&MockObject => $this->makeCustomer(), range(1, $customers)));
        $this->customerCollectionFactory->method('create')->willReturn($collection);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);
    }

    /**
     * @return void
     */
    public function testRunCountsContactsYespoRefusedInlineAndReportsTheReason(): void
    {
        $this->onePageOf(3);
        $this->apiClient->method('contactsBulkUpdate')->willReturn([
            'asyncSessionId' => 'sess-1',
            'failedContacts' => ['channels' => [], 'error' => 'Invalid phone number'],
        ]);
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with('SEND_CONTACTS_BULK_FAILED', 'Yespo rejected 1 contact(s): Invalid phone number', $this->anything());

        $result = $this->service->run();

        $this->assertSame('started', $result['status']);
        $this->assertSame(2, $result['total']);
        $this->assertSame(1, $result['rejected'] ?? null);
        $this->assertNull($result['stoppedAtPage'] ?? null);
        $this->assertInstanceOf(ApiException::class, $result['error']);
        $this->assertSame('Yespo rejected 1 contact(s): Invalid phone number', $result['error']->getMessage());
    }

    /**
     * @return void
     */
    public function testRunAddsUpTheRejectionsOfSeveralPages(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(2);
        $collection = $this->makeCollection(4, 2, [$this->makeCustomer(), $this->makeCustomer()]);
        $this->customerCollectionFactory->method('create')->willReturn($collection);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);
        $this->apiClient->method('contactsBulkUpdate')->willReturn([
            'asyncSessionId' => 'sess-1',
            'failedContacts' => [['error' => 'a'], ['error' => 'b']],
        ]);

        $result = $this->service->run();

        $this->assertSame(0, $result['total']);
        $this->assertSame(4, $result['rejected'] ?? null);
    }

    /**
     * @return void
     */
    public function testRunFailsWhenYespoRefusedEverythingAndGaveNoSession(): void
    {
        $this->onePageOf(2);
        $this->apiClient->method('contactsBulkUpdate')->willReturn([
            'failedContacts' => [['error' => 'Invalid email address'], ['error' => 'Invalid email address']],
        ]);
        $this->stateWriter->expects($this->never())->method('save');

        $result = $this->service->run();

        $this->assertSame('failed', $result['status']);
        $this->assertSame(0, $result['total']);
        $this->assertSame('Yespo rejected 2 contact(s): Invalid email address', $result['error']?->getMessage());
    }

    /**
     * @return void
     */
    public function testRunTreatsAnAnswerWithNeitherSessionNorRejectionsAsARetryableError(): void
    {
        $this->onePageOf(1);
        $this->apiClient->expects($this->exactly(5))->method('contactsBulkUpdate')->willReturn(['failedContacts' => []]);

        $result = $this->service->run();

        $this->assertSame('failed', $result['status']);
        $this->assertTrue($result['error']?->isRetryable());
    }

    /**
     * @return void
     */
    public function testRunMarksTheRunFailedWhenItStoppedAtAPage(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getContactsBulkBatchSize')->willReturn(1);
        $collection = $this->makeCollection(2, 2, [$this->makeCustomer()]);
        $this->customerCollectionFactory->method('create')->willReturn($collection);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '1']);
        $calls = 0;
        $this->apiClient->method('contactsBulkUpdate')->willReturnCallback(
            function () use (&$calls): array {
                if (++$calls === 1) {
                    return ['asyncSessionId' => 'sess-1'];
                }
                throw new ApiException('Unauthorized', false, 401);
            }
        );
        $saved = [];
        $this->stateWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saved): void {
                $saved[$path] = $value;
            }
        );

        $this->service->run();

        $this->assertSame(Config::BULK_SYNC_STATUS_FAILED, $saved['yespo_cdp_contacts/sync/last_bulk_status']);
    }
}
