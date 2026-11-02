<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue\Consumer;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Sends web tracking events to Yespo.
 */
class EventConsumer
{
    /**
     * @param ApiClientInterface $apiClient
     * @param MonitoringLogger $monitoringLogger
     * @param Logger $logger
     * @param SerializerInterface $serializer
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Logger $logger,
        private readonly SerializerInterface $serializer
    ) {
    }

    /**
     * @param string $message
     * @return void
     */
    public function process(string $message): void
    {
        try {
            /** @var array<string, mixed> $data */
            $data = (array) $this->serializer->unserialize($message);
        } catch (\InvalidArgumentException) {
            $data = [];
        }

        if (isset($data['batch']) && is_array($data['batch'])) {
            $delayMs = max(0, (int) ($data['delayMs'] ?? 0));
            $sent    = 0;
            foreach ($data['batch'] as $event) {
                if (!is_array($event)) {
                    continue;
                }
                if ($sent++ > 0 && $delayMs > 0) {
                    usleep($delayMs * 1000);
                }
                /** @var array<string, mixed> $event */
                $this->processEvent($event);
            }
            return;
        }

        $this->processEvent($data);
    }

    /**
     * @param array<string, mixed> $data
     * @return void
     */
    private function processEvent(array $data): void
    {
        $generalInfo = is_array($data['GeneralInfo'] ?? null) ? $data['GeneralInfo'] : [];
        $eventName   = (string) ($generalInfo['eventName'] ?? '');

        try {
            $response = $this->apiClient->sendTrackingEvent($data);
            $this->monitoringLogger->logInfo(
                $this->successCode($eventName),
                $this->monitoringLogger->buildData([
                    'requestBody'  => $data,
                    'responseBody' => $response,
                    'statusCode'   => $this->apiClient->getLastStatusText(),
                ])
            );
        } catch (ApiException $e) {
            $this->monitoringLogger->logError(
                $this->errorCode($eventName),
                $e->getMessage(),
                $this->monitoringLogger->buildData([
                    'requestBody'  => $data,
                    'responseBody' => $this->apiClient->getLastResponseBodyDecoded(),
                    'statusCode'   => $this->apiClient->getLastStatusText(),
                ])
            );
        } catch (\Throwable $e) {
            $this->logger->error('EventConsumer::process: ' . $e->getMessage());
        }
    }

    /**
     * @param string $eventName
     * @return string
     */
    private function successCode(string $eventName): string
    {
        return match ($eventName) {
            'StatusCart'     => EventCode::WEB_TRACKING_STATUSCART_SUCCESS,
            'PurchasedItems' => EventCode::WEB_TRACKING_PURCHASED_ITEMS_SUCCESS,
            'CustomerData'   => EventCode::WEB_TRACKING_CUSTOMER_DATA_SUCCESS,
            'AddToWishlist'  => EventCode::WEB_TRACKING_ADDTOWISHLIST_SUCCESS,
            default          => EventCode::WEB_TRACKING_SUCCESS,
        };
    }

    /**
     * @param string $eventName
     * @return string
     */
    private function errorCode(string $eventName): string
    {
        return match ($eventName) {
            'StatusCart'     => EventCode::WEB_TRACKING_STATUSCART_ERROR,
            'PurchasedItems' => EventCode::WEB_TRACKING_PURCHASED_ITEMS_ERROR,
            'CustomerData'   => EventCode::WEB_TRACKING_CUSTOMER_DATA_ERROR,
            'AddToWishlist'  => EventCode::WEB_TRACKING_ADDTOWISHLIST_ERROR,
            default          => EventCode::WEB_TRACKING_FAILED,
        };
    }
}
