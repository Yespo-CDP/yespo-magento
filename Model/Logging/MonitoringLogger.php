<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Logging;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;

/**
 * Writes integration events and errors to the Yespo monitoring log.
 */
class MonitoringLogger
{
    private const TYPE_CMS    = 'Magento';
    private const LEVEL_INFO  = 'INFO';
    private const LEVEL_ERROR = 'ERROR';

    /**
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param Logger $logger
     * @param StoreManagerInterface $storeManager
     * @param SerializerInterface $serializer
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly StoreManagerInterface $storeManager,
        private readonly SerializerInterface $serializer
    ) {
    }

    /**
     * @param array<string, mixed> $context
     * @return string
     */
    public function buildData(array $context = []): string
    {
        $domain = '';
        try {
            $websiteId = $this->config->getConnectedWebsiteId();
            $website   = $websiteId !== null ? $this->storeManager->getWebsite($websiteId) : null;
            $store     = $website instanceof Website ? $website->getDefaultStore() : null;
            if (!$store instanceof Store) {
                $store = $this->storeManager->getStore();
            }
            // @phpstan-ignore-next-line
            $domain = (string) parse_url((string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true), PHP_URL_HOST); // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
        } catch (\Throwable $e) {
            $this->logger->warning('Monitoring event is sent without the store domain: ' . $e->getMessage());
        }

        try {
            return (string) $this->serializer->serialize(array_merge(['domain' => $domain], $context));
        } catch (\InvalidArgumentException) {
            return '';
        }
    }

    /**
     * @param string $message
     * @param string $data
     * @return void
     */
    public function logInfo(string $message, string $data = ''): void
    {
        $this->send($message, '', $data, self::LEVEL_INFO);
    }

    /**
     * @param string $message
     * @param string $errorMessage
     * @param string $data
     * @return void
     */
    public function logError(string $message, string $errorMessage, string $data = ''): void
    {
        $this->send($message, $errorMessage, $data, self::LEVEL_ERROR);
    }

    /**
     * @param string $message
     * @param string $errorMessage
     * @param string $data
     * @param string $logLevel
     * @return void
     */
    private function send(string $message, string $errorMessage, string $data, string $logLevel): void
    {
        $this->logLocally($message, $errorMessage, $data, $logLevel);

        try {
            $payload = [
                'orgId'        => (int) $this->config->getOrgId(),
                'typeCMS'      => self::TYPE_CMS,
                'errorMessage' => $errorMessage,
                'data'         => $data,
                'message'      => $message,
                'log_level'    => $logLevel,
            ];

            $this->apiClient->postLog($this->config->getLogUrl(), $payload);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('MonitoringLogger failed to send event "%s": %s', $message, $e->getMessage())
            );
        }
    }

    /**
     * @param string $data
     * @return string
     */
    private function withoutRequestBody(string $data): string
    {
        try {
            $decoded = $this->serializer->unserialize($data);
            if (!is_array($decoded)) {
                return $data;
            }
            unset($decoded['requestBody']);

            return (string) $this->serializer->serialize($decoded);
        } catch (\InvalidArgumentException) {
            return $data;
        }
    }

    /**
     * @param string $message
     * @param string $errorMessage
     * @param string $data
     * @param string $logLevel
     * @return void
     */
    private function logLocally(string $message, string $errorMessage, string $data, string $logLevel): void
    {
        if ($logLevel !== self::LEVEL_ERROR && !$this->config->isDebugEnabled()) {
            return;
        }

        $line = $errorMessage !== ''
            ? sprintf('Yespo Monitoring [%s]: %s', $message, $errorMessage)
            : sprintf('Yespo Monitoring [%s]', $message);

        if ($this->config->isDebugEnabled() && $data !== '') {
            $line .= ' | ' . $this->withoutRequestBody($data);
        }

        if ($logLevel === self::LEVEL_ERROR) {
            $this->logger->error($line);
            return;
        }

        $this->logger->info($line);
    }
}
