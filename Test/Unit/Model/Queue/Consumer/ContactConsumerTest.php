<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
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
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Consumer\ContactConsumer;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerFactory;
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

        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->deleteEraseRateLimiter->method('tryReserveSlot')->willReturn(true);
        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $this->consumer = new ContactConsumer(
            $this->serializer,
            $this->customerFactory,
            $this->customerMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->logger,
            $this->deleteEraseRateLimiter,
            $this->monitoringLogger,
            $this->dataSyncState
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
        $customer->method('load')->willReturnSelf();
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
        $customer->method('load')->willReturnSelf();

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
        $customer->method('load')->willReturnSelf();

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
            ->with(9, $this->isType('string'), 'boom', $this->anything());
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('delete');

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
        $this->dataSyncState->expects($this->once())->method('save')->with([
            'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
        ]);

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
        $this->dataSyncState->expects($this->once())->method('save')->with([
            'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
        ]);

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
        $this->dataSyncState->expects($this->once())->method('save')->with([
            'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
        ]);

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
        $this->consumer = new ContactConsumer(
            $this->serializer,
            $this->customerFactory,
            $this->customerMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->logger,
            $this->deleteEraseRateLimiter,
            $this->monitoringLogger,
            $this->dataSyncState
        );

        $this->apiClient->expects($this->never())->method('deleteContactByExternalId');
        $this->retryQueue->expects($this->once())->method('createDeferred')
            ->with('yespo.contact.delete', ['customer_id' => 5, 'erase' => true]);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->retryQueue->expects($this->never())->method('reschedule');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true}');
    }

    public function testProcessDeleteMessageEraseRateLimitExhaustedWithRetryIdTouchesNothing(): void
    {
        $payload = ['customer_id' => 5, 'erase' => true, '_retry_id' => 7];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->deleteEraseRateLimiter = $this->createMock(DeleteEraseRateLimiter::class);
        $this->deleteEraseRateLimiter->method('tryReserveSlot')->willReturn(false);
        $this->consumer = new ContactConsumer(
            $this->serializer,
            $this->customerFactory,
            $this->customerMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->logger,
            $this->deleteEraseRateLimiter,
            $this->monitoringLogger,
            $this->dataSyncState
        );

        $this->apiClient->expects($this->never())->method('deleteContactByExternalId');
        $this->retryQueue->expects($this->never())->method('createDeferred');
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->retryQueue->expects($this->never())->method('reschedule');
        $this->retryQueue->expects($this->never())->method('delete');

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
            ->with(4, $this->isType('string'), 'boom', $this->anything());
        $this->retryQueue->expects($this->never())->method('createFirstFailure');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true,"_retry_id":4}');
    }

    public function testProcessDeleteMessageDoesNothingWhenCustomerIdMissing(): void
    {
        $this->serializer->method('unserialize')->willReturn([]);
        $this->apiClient->expects($this->never())->method('deleteContactByExternalId');

        $this->consumer->processDeleteMessage('{}');
    }

    public function testProcessSyncMessageSkipsWhenAccountDisconnected(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isEnabled')->willReturn(false);
        $this->consumer = new ContactConsumer(
            $this->serializer,
            $this->customerFactory,
            $this->customerMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->logger,
            $this->deleteEraseRateLimiter,
            $this->monitoringLogger,
            $this->dataSyncState
        );

        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, '_retry_id' => 9]);

        $this->customerFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('addOrUpdateContact');
        $this->retryQueue->expects($this->never())->method('delete');
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $this->consumer->processSyncMessage('{"customer_id":5,"_retry_id":9}');
    }

    public function testProcessDeleteMessageSkipsWhenAccountDisconnected(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isEnabled')->willReturn(false);
        $this->consumer = new ContactConsumer(
            $this->serializer,
            $this->customerFactory,
            $this->customerMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->logger,
            $this->deleteEraseRateLimiter,
            $this->monitoringLogger,
            $this->dataSyncState
        );

        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, 'erase' => true, '_retry_id' => 11]);

        $this->apiClient->expects($this->never())->method('deleteContactByExternalId');
        $this->retryQueue->expects($this->never())->method('delete');
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true,"_retry_id":11}');
    }

    public function testProcessSyncMessageSkipsWhenDataSyncDisabled(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->consumer = new ContactConsumer(
            $this->serializer,
            $this->customerFactory,
            $this->customerMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->logger,
            $this->deleteEraseRateLimiter,
            $this->monitoringLogger,
            $this->dataSyncState
        );

        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, '_retry_id' => 9]);

        $this->customerFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('addOrUpdateContact');
        $this->retryQueue->expects($this->never())->method('delete');
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $this->consumer->processSyncMessage('{"customer_id":5,"_retry_id":9}');
    }

    public function testProcessDeleteMessageSkipsWhenDataSyncDisabled(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->consumer = new ContactConsumer(
            $this->serializer,
            $this->customerFactory,
            $this->customerMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->logger,
            $this->deleteEraseRateLimiter,
            $this->monitoringLogger,
            $this->dataSyncState
        );

        $this->serializer->method('unserialize')->willReturn(['customer_id' => 5, 'erase' => true, '_retry_id' => 11]);

        $this->apiClient->expects($this->never())->method('deleteContactByExternalId');
        $this->retryQueue->expects($this->never())->method('delete');
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $this->consumer->processDeleteMessage('{"customer_id":5,"erase":true,"_retry_id":11}');
    }
}
