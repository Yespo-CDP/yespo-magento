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
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Consumer\EventConsumer;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class EventConsumerTest extends TestCase
{
    private ApiClientInterface&MockObject $apiClient;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Logger&MockObject $logger;
    private SerializerInterface&MockObject $serializer;
    private Config&MockObject $config;
    private bool $integrationEnabled = true;
    private EventConsumer $consumer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->apiClient        = $this->createMock(ApiClientInterface::class);
        $this->monitoringLogger = $this->createMock(MonitoringLogger::class);
        $this->logger           = $this->createMock(Logger::class);
        $this->serializer       = $this->createMock(SerializerInterface::class);
        $this->config           = $this->createMock(Config::class);
        $this->config->method('isEnabledRaw')->willReturnCallback(fn (): bool => $this->integrationEnabled);

        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $this->consumer = new EventConsumer(
            $this->apiClient,
            $this->monitoringLogger,
            $this->logger,
            $this->serializer,
            $this->config
        );
    }

    /**
     * @return void
     */
    public function testProcessDiscardsEventsWhileTheIntegrationIsDisabledOrPaused(): void
    {
        $this->integrationEnabled = false;
        $this->serializer->expects($this->never())->method('unserialize');
        $this->apiClient->expects($this->never())->method('sendTrackingEvent');
        $this->monitoringLogger->expects($this->never())->method('logInfo');
        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->logger->expects($this->once())->method('info')->with($this->stringContains('discarded'));

        $this->consumer->process(
            '{"batch":[{"GeneralInfo":{"eventName":"CustomerData"}},{"GeneralInfo":{"eventName":"PurchasedItems"}}]}'
        );
    }

    /**
     * @return void
     */
    public function testProcessSendsSingleEventAndLogsSuccess(): void
    {
        $payload = ['GeneralInfo' => ['eventName' => 'ProductPage', 'cookies' => ['sc' => 'sc-guid']]];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->expects($this->once())->method('sendTrackingEvent')->with($payload)->willReturn([]);
        $this->apiClient->method('getLastStatusText')->willReturn('200 OK');

        $this->monitoringLogger->expects($this->once())->method('logInfo')->with(
            EventCode::WEB_TRACKING_SUCCESS,
            $this->anything()
        );
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->consumer->process('{"GeneralInfo":{"eventName":"ProductPage"}}');
    }

    /**
     * @return void
     */
    public function testProcessLogsStatusCartSuccessCodeForStatusCartEvent(): void
    {
        $payload = ['GeneralInfo' => ['eventName' => 'StatusCart', 'cookies' => ['sc' => 'sc-guid']]];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('sendTrackingEvent')->willReturn([]);

        $this->monitoringLogger->expects($this->once())->method('logInfo')->with(
            EventCode::WEB_TRACKING_STATUSCART_SUCCESS,
            $this->anything()
        );

        $this->consumer->process('irrelevant, serializer is mocked');
    }

    /**
     * @return void
     */
    public function testProcessLogsAddToWishlistSuccessCodeForAddToWishlistEvent(): void
    {
        $payload = ['GeneralInfo' => ['eventName' => 'AddToWishlist', 'cookies' => ['sc' => 'sc-guid']]];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('sendTrackingEvent')->willReturn([]);

        $this->monitoringLogger->expects($this->once())->method('logInfo')->with(
            EventCode::WEB_TRACKING_ADDTOWISHLIST_SUCCESS,
            $this->anything()
        );

        $this->consumer->process('irrelevant, serializer is mocked');
    }

    /**
     * @return void
     */
    public function testProcessLogsPurchasedItemsErrorCodeOnApiException(): void
    {
        $payload = ['GeneralInfo' => ['eventName' => 'PurchasedItems', 'cookies' => ['sc' => 'sc-guid']]];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('sendTrackingEvent')->willThrowException(new ApiException('HTTP 400', false, 400));
        $this->apiClient->method('getLastResponseBodyDecoded')->willReturn([]);
        $this->apiClient->method('getLastStatusText')->willReturn('400 Bad Request');

        $this->monitoringLogger->expects($this->once())->method('logError')->with(
            EventCode::WEB_TRACKING_PURCHASED_ITEMS_ERROR,
            'HTTP 400',
            $this->anything()
        );

        $this->consumer->process('irrelevant, serializer is mocked');
    }

    /**
     * @return void
     */
    public function testProcessLogsAddToWishlistErrorCodeOnApiException(): void
    {
        $payload = ['GeneralInfo' => ['eventName' => 'AddToWishlist', 'cookies' => ['sc' => 'sc-guid']]];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('sendTrackingEvent')->willThrowException(new ApiException('HTTP 429', true, 429));
        $this->apiClient->method('getLastResponseBodyDecoded')->willReturn([]);
        $this->apiClient->method('getLastStatusText')->willReturn('429 Too Many Requests');

        $this->monitoringLogger->expects($this->once())->method('logError')->with(
            EventCode::WEB_TRACKING_ADDTOWISHLIST_ERROR,
            'HTTP 429',
            $this->anything()
        );

        $this->consumer->process('irrelevant, serializer is mocked');
    }

    /**
     * @return void
     */
    public function testProcessLogsCustomerDataErrorCodeOnApiException(): void
    {
        $payload = ['GeneralInfo' => ['eventName' => 'CustomerData', 'cookies' => ['sc' => 'sc-guid']]];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('sendTrackingEvent')->willThrowException(new ApiException('HTTP 429', true, 429));
        $this->apiClient->method('getLastResponseBodyDecoded')->willReturn([]);
        $this->apiClient->method('getLastStatusText')->willReturn('429 Too Many Requests');

        $this->monitoringLogger->expects($this->once())->method('logError')->with(
            EventCode::WEB_TRACKING_CUSTOMER_DATA_ERROR,
            'HTTP 429',
            $this->anything()
        );

        $this->consumer->process('irrelevant, serializer is mocked');
    }

    /**
     * @return void
     */
    public function testProcessNeverRetriesOrRequeuesOnFailure(): void
    {
        $payload = ['GeneralInfo' => ['eventName' => 'ProductPage', 'cookies' => ['sc' => 'sc-guid']]];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('sendTrackingEvent')->willThrowException(new ApiException('HTTP 500', true, 500));
        $this->apiClient->method('getLastResponseBodyDecoded')->willReturn([]);
        $this->apiClient->method('getLastStatusText')->willReturn('500 Internal Server Error');

        $this->monitoringLogger->expects($this->once())->method('logError');

        $this->consumer->process('irrelevant, serializer is mocked');
    }

    /**
     * @return void
     */
    public function testProcessSendsEachEventInABatchSeparately(): void
    {
        $batch = [
            'batch' => [
                ['GeneralInfo' => ['eventName' => 'CustomerData', 'cookies' => ['sc' => 'sc-guid']]],
                ['GeneralInfo' => ['eventName' => 'PurchasedItems', 'cookies' => ['sc' => 'sc-guid']]],
            ],
        ];
        $this->serializer->method('unserialize')->willReturn($batch);

        $sentEventNames = [];
        $this->apiClient->method('sendTrackingEvent')->willReturnCallback(
            function (array $data) use (&$sentEventNames): array {
                $sentEventNames[] = $data['GeneralInfo']['eventName'];
                return [];
            }
        );

        $this->consumer->process('irrelevant, serializer is mocked');

        $this->assertSame(['CustomerData', 'PurchasedItems'], $sentEventNames);
    }

    /**
     * @return void
     */
    public function testProcessSpacesBatchEventsByDelayMs(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'batch'   => [
                ['GeneralInfo' => ['eventName' => 'CustomerData', 'cookies' => ['sc' => 'sc-guid']]],
                'not-an-event',
                ['GeneralInfo' => ['eventName' => 'PurchasedItems', 'cookies' => ['sc' => 'sc-guid']]],
            ],
            'delayMs' => 50,
        ]);

        $sentAt = [];
        $this->apiClient->method('sendTrackingEvent')->willReturnCallback(
            function (array $data) use (&$sentAt): array {
                $sentAt[$data['GeneralInfo']['eventName']] = microtime(true);
                return [];
            }
        );

        $this->consumer->process('irrelevant, serializer is mocked');

        $this->assertSame(['CustomerData', 'PurchasedItems'], array_keys($sentAt));
        $this->assertGreaterThanOrEqual(0.045, $sentAt['PurchasedItems'] - $sentAt['CustomerData']);
    }

    /**
     * @return void
     */
    public function testProcessSwallowsUnexpectedExceptionsWithoutThrowing(): void
    {
        $this->serializer->method('unserialize')->willThrowException(new \InvalidArgumentException('bad json'));

        $this->apiClient->expects($this->never())->method('sendTrackingEvent');

        $this->consumer->process('not valid json');
    }

    /**
     * @return void
     */
    public function testInvalidKeyIsReportedUnderTheEventsErrorCode(): void
    {
        $payload = ['GeneralInfo' => ['eventName' => 'StatusCart', 'cookies' => ['sc' => 'sc-guid']]];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('sendTrackingEvent')->willThrowException(new ApiException('HTTP 401', false, 401));

        $this->monitoringLogger->expects($this->never())->method('logInfo');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::WEB_TRACKING_STATUSCART_ERROR, 'HTTP 401', $this->anything());

        $this->consumer->process('irrelevant, serializer is mocked');
    }

    /**
     * @return void
     */
    public function testConnectionErrorIsReportedUnderTheGenericTrackingCode(): void
    {
        $payload = ['GeneralInfo' => ['eventName' => 'ProductPage', 'cookies' => ['sc' => 'sc-guid']]];
        $this->serializer->method('unserialize')->willReturn($payload);
        $this->apiClient->method('sendTrackingEvent')
            ->willThrowException(new ApiException('Connection refused', true, 0));

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::WEB_TRACKING_FAILED, 'Connection refused', $this->anything());

        $this->consumer->process('irrelevant, serializer is mocked');
    }

    /**
     * @return void
     */
    public function testAFailedEventDoesNotStopTheRestOfItsBatch(): void
    {
        $customerData   = ['GeneralInfo' => ['eventName' => 'CustomerData', 'cookies' => ['sc' => 'sc-guid']]];
        $purchasedItems = ['GeneralInfo' => ['eventName' => 'PurchasedItems', 'cookies' => ['sc' => 'sc-guid']]];
        $this->serializer->method('unserialize')->willReturn(['batch' => [$customerData, $purchasedItems]]);

        $sent = [];
        $this->apiClient->method('sendTrackingEvent')->willReturnCallback(
            function (array $event) use (&$sent): array {
                $sent[] = $event['GeneralInfo']['eventName'];
                if ($event['GeneralInfo']['eventName'] === 'CustomerData') {
                    throw new ApiException('HTTP 503', true, 503);
                }
                return [];
            }
        );
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::WEB_TRACKING_CUSTOMER_DATA_ERROR, $this->anything(), $this->anything());
        $this->monitoringLogger->expects($this->once())->method('logInfo')
            ->with(EventCode::WEB_TRACKING_PURCHASED_ITEMS_SUCCESS, $this->anything());

        $this->consumer->process('irrelevant, serializer is mocked');

        $this->assertSame(['CustomerData', 'PurchasedItems'], $sent);
    }

    /**
     * @return void
     */
    public function testAnEventWithoutTheScCookieIsSkippedNotSentAndNotReportedAsAnError(): void
    {
        $this->serializer->method('unserialize')->willReturn(
            ['GeneralInfo' => ['eventName' => 'StatusCart', 'externalCustomerId' => '7']]
        );
        $this->apiClient->expects($this->never())->method('sendTrackingEvent');
        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->monitoringLogger->expects($this->never())->method('logInfo');
        $this->logger->expects($this->once())->method('info')
            ->with($this->stringContains('StatusCart skipped'));

        $this->consumer->process('irrelevant, serializer is mocked');
    }

    /**
     * @return void
     */
    public function testABlankScCookieIsTreatedAsMissing(): void
    {
        $this->serializer->method('unserialize')->willReturn(
            ['GeneralInfo' => ['eventName' => 'AddToWishlist', 'cookies' => ['sc' => '  ']]]
        );
        $this->apiClient->expects($this->never())->method('sendTrackingEvent');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->consumer->process('irrelevant, serializer is mocked');
    }

    /**
     * @return void
     */
    public function testOnlyTheEventsWithTheCookieOfABatchAreSent(): void
    {
        $withoutCookie = ['GeneralInfo' => ['eventName' => 'CustomerData']];
        $withCookie    = ['GeneralInfo' => ['eventName' => 'PurchasedItems', 'cookies' => ['sc' => 'sc-guid']]];
        $this->serializer->method('unserialize')->willReturn(['batch' => [$withoutCookie, $withCookie]]);

        $sent = [];
        $this->apiClient->method('sendTrackingEvent')->willReturnCallback(
            function (array $event) use (&$sent): array {
                $sent[] = $event['GeneralInfo']['eventName'];
                return [];
            }
        );
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->consumer->process('irrelevant, serializer is mocked');

        $this->assertSame(['PurchasedItems'], $sent);
    }
}
