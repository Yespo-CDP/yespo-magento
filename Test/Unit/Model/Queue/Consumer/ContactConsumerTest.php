<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue\Consumer;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\CustomerMapper;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Contact\DeleteEraseRateLimiter;
use Yespo\Cdp\Model\Contact\FailedContactsExtractor;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Consumer\ContactConsumer;
use Yespo\Cdp\Model\Queue\InactiveMessageHolder;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ContactConsumerTest extends TestCase
{
    private SerializerInterface&MockObject $serializer;
    private CustomerFactory&MockObject $customerFactory;
    private CustomerMapper&MockObject $customerMapper;
    private ApiClientInterface&MockObject $apiClient;
    private RetryQueue&MockObject $retryQueue;
    private Config&MockObject $config;
    private Logger&MockObject $logger;
    private DeleteEraseRateLimiter&MockObject $deleteEraseRateLimiter;
    private MonitoringLogger&MockObject $monitoringLogger;
    private DataSyncState&MockObject $dataSyncState;
    private InactiveMessageHolder&MockObject $messageHolder;
    private ContactConsumer $consumer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->serializer             = $this->createMock(SerializerInterface::class);
        $this->customerFactory        = $this->createMock(CustomerFactory::class);
        $this->customerMapper         = $this->createMock(CustomerMapper::class);
        $this->apiClient              = $this->createMock(ApiClientInterface::class);
        $this->retryQueue             = $this->createMock(RetryQueue::class);
        $this->config                 = $this->createMock(Config::class);
        $this->logger                 = $this->createMock(Logger::class);
        $this->deleteEraseRateLimiter = $this->createMock(DeleteEraseRateLimiter::class);
        $this->monitoringLogger       = $this->createMock(MonitoringLogger::class);
        $this->dataSyncState          = $this->createMock(DataSyncState::class);
        $this->messageHolder          = $this->createMock(InactiveMessageHolder::class);

        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->messageHolder->method('isActive')->willReturn(true);
        $this->deleteEraseRateLimiter->method('tryReserveSlot')->willReturn(true);
        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $this->consumer = new ContactConsumer(
            $this->serializer,
            $this->customerFactory,
            $this->createMock(CustomerResource::class),
            $this->customerMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->logger,
            $this->deleteEraseRateLimiter,
            $this->monitoringLogger,
            $this->dataSyncState,
            $this->messageHolder,
            new FailedContactsExtractor()
        );
    }

    /**
     * @param int $id
     * @return Customer&MockObject
     */
    private function makeLoadedCustomer(int $id): Customer&MockObject
    {
        $customer = $this->getMockBuilder(Customer::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load'])
            ->getMock();
        $customer->setId($id);
        return $customer;
    }

    public function testProcessSyncMessageSuccessDeletesRetryRowAndCallsAddOrUpdateContact(): void
    {
        $payload  = ['customer_id' => 5, '_retry_id' => 9];
        $customer = $this->makeLoadedCustomer(5);

        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->with($customer)->willReturn(['externalCustomerId' => '5']);

        $this->apiClient->expects($this->once())->method('addOrUpdateContact')->with(['externalCustomerId' => '5']);
        $this->retryQueue->expects($this->once())->method('delete')->with(9);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $this->consumer->processSyncMessage('{"customer_id":5,"_retry_id":9}');
    }

    /**
     * @return void
     */
    public function testProcessSyncMessageClearsAbsentFieldsThroughTheBulkImport(): void
    {
        $customer = $this->makeLoadedCustomer(5);
        $customer->setData('website_id', 2);

        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, 'reset_absent' => true, '_retry_id' => 9]);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5', 'email' => 'a@b.c']);
        $this->customerMapper->method('getContactFieldsToUpdate')->with(2)->willReturn(['email', 'sms', 'address']);
        $this->config->method('getCustomFieldIds')->willReturn([10]);

        $this->apiClient->expects($this->never())->method('addOrUpdateContact');
        $this->apiClient->expects($this->once())->method('contactsBulkUpdate')->with([
            'contacts'        => [['externalCustomerId' => '5', 'email' => 'a@b.c']],
            'dedupeOn'        => 'externalCustomerId',
            'contactFields'   => ['email', 'sms', 'address'],
            'customFieldsIDs' => [10],
        ])->willReturn(['asyncSessionId' => 's-1']);
        $this->retryQueue->expects($this->once())->method('delete')->with(9);

        $this->consumer->processSyncMessage('{}');
    }

    public function testProcessSyncMessageLogsAContactTheBulkImportRejectedWithoutRetrying(): void
    {
        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, 'reset_absent' => true]);
        $this->customerFactory->method('create')->willReturn($this->makeLoadedCustomer(5));
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->config->method('getCustomFieldIds')->willReturn([]);
        $this->serializer->expects($this->never())->method('serialize');
        $this->apiClient->method('contactsBulkUpdate')
            ->with($this->callback(static fn (array $payload): bool => !isset($payload['customFieldsIDs'])))
            ->willReturn(['failedContacts' => [
                'channels' => [['type' => 'email', 'value' => 'a@b.c']],
                'error'    => 'INVALID_EMAIL',
            ]]);

        $this->logger->expects($this->once())->method('warning')->with($this->logicalAnd(
            $this->stringContains('INVALID_EMAIL'),
            $this->logicalNot($this->stringContains('a@b.c'))
        ));
        $this->retryQueue->expects($this->never())->method('createFirstFailure');

        $this->consumer->processSyncMessage('{}');
    }

    public function testProcessSyncMessageLogsTheRejectedContactDataOnlyWithDebug(): void
    {
        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, 'reset_absent' => true]);
        $this->customerFactory->method('create')->willReturn($this->makeLoadedCustomer(5));
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->config->method('getCustomFieldIds')->willReturn([]);
        $this->config->method('isDebugEnabled')->willReturn(true);
        $this->serializer->method('serialize')->willReturn('[{"channels":"a@b.c","error":"INVALID_EMAIL"}]');
        $this->apiClient->method('contactsBulkUpdate')
            ->willReturn(['failedContacts' => ['channels' => [], 'error' => 'INVALID_EMAIL']]);

        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('a@b.c'));

        $this->consumer->processSyncMessage('{}');
    }

    public function testProcessSyncMessageRetriesAFailedBulkClearLikeAnyContactSync(): void
    {
        $payload = ['customer_id' => 5, 'reset_absent' => true];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($this->makeLoadedCustomer(5));
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->config->method('getCustomFieldIds')->willReturn([]);
        $this->apiClient->method('contactsBulkUpdate')->willThrowException(new ApiException('HTTP 503', true, 503));

        $this->retryQueue->expects($this->once())->method('createFirstFailure')
            ->with('yespo.contact.sync', $payload);

        $this->consumer->processSyncMessage('{}');
    }

    public function testProcessSyncMessageSuccessWithoutRetryIdDoesNotTouchRetryQueue(): void
    {
        $payload  = ['customer_id' => 5];
        $customer = $this->makeLoadedCustomer(5);

        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);

        $this->apiClient->expects($this->once())->method('addOrUpdateContact');
        $this->retryQueue->expects($this->never())->method('delete');

        $this->consumer->processSyncMessage('{"customer_id":5}');
    }

    public function testProcessSyncMessageCustomerNotFoundDeletesRetryRowAndSkipsApiCall(): void
    {
        $payload  = ['customer_id' => 999, '_retry_id' => 3];
        $customer = $this->getMockBuilder(Customer::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load'])
            ->getMock();

        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);

        $this->apiClient->expects($this->never())->method('addOrUpdateContact');
        $this->retryQueue->expects($this->once())->method('delete')->with(3);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $this->consumer->processSyncMessage('{"customer_id":999,"_retry_id":3}');
    }

    public function testProcessSyncMessageCustomerNotFoundWithoutRetryIdDoesNothing(): void
    {
        $payload  = ['customer_id' => 999];
        $customer = $this->getMockBuilder(Customer::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load'])
            ->getMock();

        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);

        $this->apiClient->expects($this->never())->method('addOrUpdateContact');
        $this->retryQueue->expects($this->never())->method('delete');

        $this->consumer->processSyncMessage('{"customer_id":999}');
    }

    public function testProcessSyncMessageApiExceptionWithoutRetryIdCreatesFirstFailure(): void
    {
        $payload  = ['customer_id' => 5];
        $customer = $this->makeLoadedCustomer(5);

        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')->willThrowException(new ApiException('boom', true, 500));

        $this->retryQueue->expects($this->once())->method('createFirstFailure')
            ->with('yespo.contact.sync', ['customer_id' => 5]);
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->retryQueue->expects($this->never())->method('delete');

        $this->consumer->processSyncMessage('{"customer_id":5}');
    }

    public function testProcessSyncMessageApiExceptionWithRetryIdRecordsAttemptFailure(): void
    {
        $payload  = ['customer_id' => 5, '_retry_id' => 9];
        $customer = $this->makeLoadedCustomer(5);

        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')->willThrowException(new ApiException('boom', true, 500));

        $this->retryQueue->expects($this->once())->method('recordAttemptFailure')
            ->with(9, $this->callback('is_string'), 'boom', $this->anything());
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('delete');

        $this->consumer->processSyncMessage('{"customer_id":5,"_retry_id":9}');
    }

    /**
     * @return void
     */
    public function testProcessSyncMessageRateLimitAndConnectionErrorsAreRetriedLater(): void
    {
        foreach ([new ApiException('HTTP 429', true, 429), new ApiException('Connection refused', true, 0)] as $error) {
            $this->setUp();
            $this->serializer->method('unserialize')->willReturn(['customer_id' => 5]);
            $this->customerFactory->method('create')->willReturn($this->makeLoadedCustomer(5));
            $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
            $this->apiClient->method('addOrUpdateContact')->willThrowException($error);

            $this->retryQueue->expects($this->once())->method('createFirstFailure')
                ->with('yespo.contact.sync', ['customer_id' => 5], RetryQueue::PROFILE_REALTIME);
            $this->monitoringLogger->expects($this->never())->method('logError');
            $this->dataSyncState->expects($this->never())->method('save');

            $this->consumer->processSyncMessage('{"customer_id":5}');
        }
    }

    /**
     * @return void
     */
    public function testProcessDeleteMessageRateLimitAndConnectionErrorsAreRetriedLater(): void
    {
        foreach ([new ApiException('HTTP 429', true, 429), new ApiException('Connection refused', true, 0)] as $error) {
            $this->setUp();
            $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, 'erase' => false]);
            $this->apiClient->method('deleteContactByExternalId')->willThrowException($error);

            $this->retryQueue->expects($this->once())->method('createFirstFailure')
                ->with('yespo.contact.delete', ['customer_id' => 5, 'erase' => false], RetryQueue::PROFILE_REALTIME);
            $this->monitoringLogger->expects($this->never())->method('logError');
            $this->dataSyncState->expects($this->never())->method('save');

            $this->consumer->processDeleteMessage('{"customer_id":5,"erase":false}');
        }
    }

    /**
     * @return void
     */
    public function testProcessSyncMessageRetriesARateLimitedContactNoSoonerThanRetryAfter(): void
    {
        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, '_retry_id' => 9]);
        $this->customerFactory->method('create')->willReturn($this->makeLoadedCustomer(5));
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')
            ->willThrowException(new ApiException('HTTP 429', true, 429, null, 600));

        $this->retryQueue->expects($this->once())->method('recordAttemptFailure')
            ->with(9, $this->anything(), $this->anything(), ['customerId' => 5], RetryQueue::PROFILE_REALTIME, 600);

        $this->consumer->processSyncMessage('{"customer_id":5,"_retry_id":9}');
    }

    public function testProcessSyncMessageHttp401WithoutRetryIdNeverQueuesRetry(): void
    {
        $payload  = ['customer_id' => 5];
        $customer = $this->makeLoadedCustomer(5);

        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')->willThrowException(new ApiException('Unauthorized', false, 401));
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);

        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->retryQueue->expects($this->never())->method('delete');
        $this->dataSyncState->expects($this->once())->method('markActiveRowInvalidKey');

        $this->consumer->processSyncMessage('{"customer_id":5}');
    }

    public function testProcessSyncMessageHttp401WithRetryIdDeletesRetryRow(): void
    {
        $payload  = ['customer_id' => 5, '_retry_id' => 9];
        $customer = $this->makeLoadedCustomer(5);

        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')->willThrowException(new ApiException('Unauthorized', false, 401));
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);

        $this->retryQueue->expects($this->once())->method('delete')->with(9);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->dataSyncState->expects($this->once())->method('markActiveRowInvalidKey');

        $this->consumer->processSyncMessage('{"customer_id":5,"_retry_id":9}');
    }

    public function testProcessSyncMessageHttp401WhenAlreadyMarkedInvalidKeyDoesNotWriteStateAgain(): void
    {
        $payload  = ['customer_id' => 5];
        $customer = $this->makeLoadedCustomer(5);

        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')->willThrowException(new ApiException('Unauthorized', false, 401));
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_INVALID_KEY);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->dataSyncState->expects($this->never())->method('markActiveRowInvalidKey');

        $this->consumer->processSyncMessage('{"customer_id":5}');
    }

    /**
     * @return void
     */
    public function testProcessSyncMessageHttp401AfterACompleteExportKeepsTheDataSyncSectionSuccessful(): void
    {
        $payload  = ['customer_id' => 5];
        $customer = $this->makeLoadedCustomer(5);
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')->willThrowException(new ApiException('Unauthorized', false, 401));
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn(true);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::SEND_CONTACT_FAILED, 'Invalid API key detected during ongoing contact sync.', $this->anything());
        $this->retryQueue->expects($this->never())->method('createFirstFailure');

        $this->consumer->processSyncMessage('{"customer_id":5}');
    }

    /**
     * @return void
     */
    public function testProcessSyncMessageHttp401DuringAnUnfinishedExportPutsTheDataSyncSectionInError(): void
    {
        $payload  = ['customer_id' => 5];
        $customer = $this->makeLoadedCustomer(5);
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')->willThrowException(new ApiException('Unauthorized', false, 401));
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn(false);

        $this->dataSyncState->expects($this->once())->method('markActiveRowInvalidKey');

        $this->consumer->processSyncMessage('{"customer_id":5}');
    }

    public function testProcessDeleteMessageHttp401NeverQueuesRetry(): void
    {
        $payload = ['customer_id' => 5, 'erase' => true];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('deleteContactByExternalId')->willThrowException(new ApiException('Unauthorized', false, 401));
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);

        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->retryQueue->expects($this->never())->method('delete');
        $this->dataSyncState->expects($this->once())->method('markActiveRowInvalidKey');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true}');
    }

    public function testProcessSyncMessageNonRetryableFailureWithoutRetryIdLogsImmediatelyAndNeverQueues(): void
    {
        $payload  = ['customer_id' => 5];
        $customer = $this->makeLoadedCustomer(5);

        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')->willThrowException(new ApiException('Bad request', false, 400));

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::SEND_CONTACT_FAILED, 'Bad request', $this->anything());
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->retryQueue->expects($this->never())->method('delete');

        $this->consumer->processSyncMessage('{"customer_id":5}');
    }

    public function testProcessSyncMessageNonRetryableFailureWithRetryIdLogsImmediatelyAndDeletesRetryRow(): void
    {
        $payload  = ['customer_id' => 5, '_retry_id' => 9];
        $customer = $this->makeLoadedCustomer(5);

        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')->willThrowException(new ApiException('Bad request', false, 400));

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::SEND_CONTACT_FAILED, 'Bad request', $this->anything());
        $this->retryQueue->expects($this->once())->method('delete')->with(9);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $this->consumer->processSyncMessage('{"customer_id":5,"_retry_id":9}');
    }

    /**
     * @return void
     */
    public function testProcessSyncMessageDuplicatedRequestOnARetryIsTreatedAsDone(): void
    {
        $payload  = ['customer_id' => 5, '_retry_id' => 9];
        $customer = $this->makeLoadedCustomer(5);
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')
            ->willThrowException(new ApiException('Duplicated request', false, 409, null, 60));

        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->retryQueue->expects($this->once())->method('delete')->with(9);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $this->consumer->processSyncMessage('{"customer_id":5,"_retry_id":9}');
    }

    public function testProcessSyncMessageDuplicatedRequestOnFirstDeliveryIsSentOnceMoreAfterAMinute(): void
    {
        $payload  = ['customer_id' => 5];
        $customer = $this->makeLoadedCustomer(5);
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->customerFactory->method('create')->willReturn($customer);
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')
            ->willThrowException(new ApiException('Duplicated request', false, 409));

        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->retryQueue->expects($this->once())->method('createFirstFailure')
            ->with('yespo.contact.sync', ['customer_id' => 5], RetryQueue::PROFILE_REALTIME, 60);

        $this->consumer->processSyncMessage('{"customer_id":5}');
    }

    /**
     * @return void
     */
    public function testProcessDeleteMessageContactNotFoundInYespoIsTreatedAsDone(): void
    {
        $payload = ['customer_id' => 5, 'erase' => true, '_retry_id' => 9];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('deleteContactByExternalId')->willThrowException(
            new ApiException('Yespo API error [abcd1234]: HTTP 400 /api/v1/contact', false, 400)
        );
        $this->apiClient->method('getLastResponseBody')->willReturn('Contact with externalCustomerId 5 was not found');

        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->retryQueue->expects($this->once())->method('delete')->with(9);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true,"_retry_id":9}');
    }

    public function testProcessDeleteMessageNonRetryableFailureLogsImmediatelyAndNeverQueues(): void
    {
        $payload = ['customer_id' => 5, 'erase' => true];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('deleteContactByExternalId')->willThrowException(new ApiException('Bad request', false, 400));

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::DELETE_CONTACT_FAILED, 'Bad request', $this->anything());
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->retryQueue->expects($this->never())->method('delete');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true}');
    }

    public function testProcessSyncMessageDoesNothingWhenCustomerIdMissing(): void
    {
        $this->serializer->method('unserialize')->willReturn([]);
        $this->customerFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('addOrUpdateContact');

        $this->consumer->processSyncMessage('{}');
    }

    public function testProcessSyncMessageDoesNothingWhenCustomerIdIsZeroOrNegative(): void
    {
        $this->serializer->method('unserialize')->willReturn(['customer_id' => -1]);
        $this->customerFactory->expects($this->never())->method('create');

        $this->consumer->processSyncMessage('{"customer_id":-1}');
    }

    public function testProcessDeleteMessageSuccessDeletesRetryRowAndCallsDeleteContact(): void
    {
        $payload = ['customer_id' => 5, 'erase' => true, '_retry_id' => 11];
        $this->serializer->method('unserialize')->willReturn($payload);

        $this->apiClient->expects($this->once())->method('deleteContactByExternalId')->with('5', true);
        $this->retryQueue->expects($this->once())->method('delete')->with(11);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true,"_retry_id":11}');
    }

    public function testProcessDeleteMessagePassesEraseFalseFromPayload(): void
    {
        $payload = ['customer_id' => 5, 'erase' => false];
        $this->serializer->method('unserialize')->willReturn($payload);

        $this->apiClient->expects($this->once())->method('deleteContactByExternalId')->with('5', false);

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":false}');
    }

    public function testProcessDeleteMessageSoftDeleteNeverConsultsEraseRateLimiter(): void
    {
        $payload = ['customer_id' => 5, 'erase' => false];
        $this->serializer->method('unserialize')->willReturn($payload);

        $this->deleteEraseRateLimiter->expects($this->never())->method('tryReserveSlot');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":false}');
    }

    public function testProcessDeleteMessageEraseRateLimitExhaustedWithoutRetryIdCreatesDeferredRow(): void
    {
        $payload = ['customer_id' => 5, 'erase' => true];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->deleteEraseRateLimiter = $this->createMock(DeleteEraseRateLimiter::class);
        $this->deleteEraseRateLimiter->method('tryReserveSlot')->willReturn(false);
        $this->deleteEraseRateLimiter->method('secondsUntilNextSlot')->willReturn(1800);
        $this->consumer = new ContactConsumer(
            $this->serializer,
            $this->customerFactory,
            $this->createMock(CustomerResource::class),
            $this->customerMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->logger,
            $this->deleteEraseRateLimiter,
            $this->monitoringLogger,
            $this->dataSyncState,
            $this->messageHolder,
            new FailedContactsExtractor()
        );

        $this->apiClient->expects($this->never())->method('deleteContactByExternalId');
        $this->retryQueue->expects($this->once())->method('createDeferred')
            ->with('yespo.contact.delete', ['customer_id' => 5, 'erase' => true], 1800);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->retryQueue->expects($this->never())->method('reschedule');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true}');
    }

    public function testProcessDeleteMessageEraseRateLimitExhaustedWithRetryIdWaitsForTheNextWindow(): void
    {
        $payload = ['customer_id' => 5, 'erase' => true, '_retry_id' => 7];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->deleteEraseRateLimiter = $this->createMock(DeleteEraseRateLimiter::class);
        $this->deleteEraseRateLimiter->method('tryReserveSlot')->willReturn(false);
        $this->deleteEraseRateLimiter->method('secondsUntilNextSlot')->willReturn(1800);
        $this->consumer = new ContactConsumer(
            $this->serializer,
            $this->customerFactory,
            $this->createMock(CustomerResource::class),
            $this->customerMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->logger,
            $this->deleteEraseRateLimiter,
            $this->monitoringLogger,
            $this->dataSyncState,
            $this->messageHolder,
            new FailedContactsExtractor()
        );

        $this->apiClient->expects($this->never())->method('deleteContactByExternalId');
        $this->retryQueue->expects($this->never())->method('createDeferred');
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->retryQueue->expects($this->never())->method('reschedule');
        $this->retryQueue->expects($this->never())->method('delete');
        $this->retryQueue->expects($this->once())->method('postpone')->with(7, 1800);

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true,"_retry_id":7}');
    }

    public function testProcessDeleteMessageApiExceptionWithoutRetryIdCreatesFirstFailure(): void
    {
        $payload = ['customer_id' => 5, 'erase' => true];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('deleteContactByExternalId')->willThrowException(new ApiException('boom', true, 500));

        $this->retryQueue->expects($this->once())->method('createFirstFailure')
            ->with('yespo.contact.delete', ['customer_id' => 5, 'erase' => true]);
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true}');
    }

    public function testProcessDeleteMessageApiExceptionWithRetryIdRecordsAttemptFailure(): void
    {
        $payload = ['customer_id' => 5, 'erase' => true, '_retry_id' => 4];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('deleteContactByExternalId')->willThrowException(new ApiException('boom', true, 500));

        $this->retryQueue->expects($this->once())->method('recordAttemptFailure')
            ->with(4, $this->callback('is_string'), 'boom', $this->anything());
        $this->retryQueue->expects($this->never())->method('createFirstFailure');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true,"_retry_id":4}');
    }

    /**
     * @return array<string, array{int, bool, bool}>
     */
    public static function eraseSlotReleaseProvider(): array
    {
        return [
            'network error gives the erase slot back' => [0, true, true],
            '5xx gives the erase slot back'           => [503, true, true],
            '429 keeps the slot'                      => [429, true, false],
            '400 keeps the slot'                      => [400, true, false],
            'manual delete has no slot'               => [503, false, false],
        ];
    }

    /**
     * @dataProvider eraseSlotReleaseProvider
     * @param int $status
     * @param bool $erase
     * @param bool $released
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('eraseSlotReleaseProvider')]
    public function testProcessDeleteMessageReleasesTheEraseSlotOnlyWhenYespoDidNotProcessIt(
        int $status,
        bool $erase,
        bool $released
    ): void {
        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, 'erase' => $erase]);
        $this->apiClient->method('deleteContactByExternalId')
            ->willThrowException(new ApiException('boom', $status === 0 || $status >= 429, $status));
        $this->deleteEraseRateLimiter->expects($released ? $this->once() : $this->never())->method('releaseSlot');

        $this->consumer->processDeleteMessage('{}');
    }

    public function testProcessDeleteMessageDoesNothingWhenCustomerIdMissing(): void
    {
        $this->serializer->method('unserialize')->willReturn([]);
        $this->apiClient->expects($this->never())->method('deleteContactByExternalId');

        $this->consumer->processDeleteMessage('{}');
    }

    /**
     * @return ContactConsumer
     */
    private function makeInactiveConsumer(): ContactConsumer
    {
        $this->messageHolder = $this->createMock(InactiveMessageHolder::class);
        $this->messageHolder->method('isActive')->willReturn(false);

        return new ContactConsumer(
            $this->serializer,
            $this->customerFactory,
            $this->createMock(CustomerResource::class),
            $this->customerMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->logger,
            $this->deleteEraseRateLimiter,
            $this->monitoringLogger,
            $this->dataSyncState,
            $this->messageHolder,
            new FailedContactsExtractor()
        );
    }

    /**
     * @return void
     */
    public function testProcessSyncMessageIsHeldForReplayWhileInactive(): void
    {
        $consumer = $this->makeInactiveConsumer();
        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, 'reset_absent' => true, '_retry_id' => 9]);

        $this->messageHolder->expects($this->once())->method('holdCustomer')->with(5, true);
        $this->customerFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('addOrUpdateContact');
        $this->retryQueue->expects($this->once())->method('delete')->with(9);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');

        $consumer->processSyncMessage('{"customer_id":5,"reset_absent":true,"_retry_id":9}');
    }

    /**
     * @return void
     */
    public function testProcessSyncMessageWithoutRetryRowIsHeldWhileInactive(): void
    {
        $consumer = $this->makeInactiveConsumer();
        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5]);

        $this->messageHolder->expects($this->once())->method('holdCustomer')->with(5, false);
        $this->retryQueue->expects($this->never())->method('delete');

        $consumer->processSyncMessage('{"customer_id":5}');
    }

    /**
     * @return void
     */
    public function testProcessDeleteMessageIsHeldForReplayWhileInactive(): void
    {
        $consumer = $this->makeInactiveConsumer();
        $this->serializer->method('unserialize')->willReturn(
            ['customer_id' => 5, 'erase' => true, 'storeId' => 3, '_retry_id' => 11]
        );

        $this->messageHolder->expects($this->once())->method('holdDelete')->with(5, true, 3);
        $this->deleteEraseRateLimiter->expects($this->never())->method('tryReserveSlot');
        $this->apiClient->expects($this->never())->method('deleteContactByExternalId');
        $this->retryQueue->expects($this->once())->method('delete')->with(11);
        $this->retryQueue->expects($this->never())->method('createDeferred');

        $consumer->processDeleteMessage('{"customer_id":5,"erase":true,"storeId":3,"_retry_id":11}');
    }

    /**
     * @return void
     */
    public function testProcessDeleteMessageA400WithoutNotFoundBodyIsReportedAsFailure(): void
    {
        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, 'erase' => true]);
        $this->apiClient->method('deleteContactByExternalId')->willThrowException(
            new ApiException('Yespo API error [abcd1234]: HTTP 400 /api/v1/contact', false, 400)
        );
        $this->apiClient->method('getLastResponseBody')->willReturn('{"error":"Invalid externalCustomerId"}');

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::DELETE_CONTACT_FAILED, $this->anything(), $this->anything());

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true}');
    }

    /**
     * @return void
     */
    public function testAnUnreadableSyncMessageIsSkippedWithoutAnException(): void
    {
        $this->serializer->method('unserialize')->willThrowException(new \InvalidArgumentException('Unable to unserialize value.'));
        $this->apiClient->expects($this->never())->method('addOrUpdateContact');

        $this->consumer->processSyncMessage('not json');
        $this->addToAssertionCount(1);
    }

    /**
     * @return void
     */
    public function testProcessDeleteMessageHttp401KeepsTheDeletionForReplay(): void
    {
        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, 'erase' => true, 'storeId' => 3]);
        $this->apiClient->method('deleteContactByExternalId')->willThrowException(new ApiException('Unauthorized', false, 401));

        $this->messageHolder->expects($this->once())->method('holdDelete')->with(5, true, 3);
        $this->messageHolder->expects($this->never())->method('parkCustomer');

        $this->consumer->processDeleteMessage('{}');
    }

    /**
     * @return void
     */
    public function testProcessSyncMessageHttp401KeepsTheContactForReplay(): void
    {
        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, '_retry_id' => 9]);
        $this->customerFactory->method('create')->willReturn($this->makeLoadedCustomer(5));
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')->willThrowException(new ApiException('Unauthorized', false, 401));

        $this->messageHolder->expects($this->once())->method('parkCustomer')->with(5, false);
        $this->messageHolder->expects($this->never())->method('holdDelete');

        $this->consumer->processSyncMessage('{}');
    }

    /**
     * @return void
     */
    public function testProcessDeleteMessageKeepsTheDeletionWhenRetriesAreExhausted(): void
    {
        $this->serializer->method('unserialize')->willReturn(
            ['customer_id' => 5, 'erase' => false, 'storeId' => 2, '_retry_id' => 4]
        );
        $this->apiClient->method('deleteContactByExternalId')->willThrowException(new ApiException('boom', true, 503));
        $this->retryQueue->method('recordAttemptFailure')->willReturn(true);

        $this->messageHolder->expects($this->once())->method('holdDelete')->with(5, false, 2);

        $this->consumer->processDeleteMessage('{}');
    }

    /**
     * @return void
     */
    public function testProcessSyncMessageKeepsTheContactWhenRetriesAreExhausted(): void
    {
        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, 'reset_absent' => true, '_retry_id' => 9]);
        $this->customerFactory->method('create')->willReturn($this->makeLoadedCustomer(5));
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('contactsBulkUpdate')->willThrowException(new ApiException('boom', true, 500));
        $this->retryQueue->method('recordAttemptFailure')->willReturn(true);

        $this->messageHolder->expects($this->once())->method('parkCustomer')->with(5, true);

        $this->consumer->processSyncMessage('{}');
    }

    /**
     * @return void
     */
    public function testProcessSyncMessageIsNotKeptWhileRetriesRemain(): void
    {
        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, '_retry_id' => 9]);
        $this->customerFactory->method('create')->willReturn($this->makeLoadedCustomer(5));
        $this->customerMapper->method('map')->willReturn(['externalCustomerId' => '5']);
        $this->apiClient->method('addOrUpdateContact')->willThrowException(new ApiException('boom', true, 500));
        $this->retryQueue->method('recordAttemptFailure')->willReturn(false);

        $this->messageHolder->expects($this->never())->method('parkCustomer');

        $this->consumer->processSyncMessage('{}');
    }
}
