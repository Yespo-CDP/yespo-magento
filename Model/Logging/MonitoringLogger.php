<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Logging;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Api\HttpClient;
use Yespo\Cdp\Model\Config;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Class MonitoringLogger
 * @package Yespo\Cdp\Model\Logging
 */
class MonitoringLogger
{
    private const TYPE_CMS    = 'Magento';
    private const LEVEL_INFO  = 'INFO';
    private const LEVEL_ERROR = 'ERROR';

    /**
     * MonitoringLogger constructor.
     * @param HttpClient $httpClient
     * @param Config $config
     * @param Logger $logger
     * @param StoreManagerInterface $storeManager
     * @param SerializerInterface $serializer
     */
    public function __construct(
        private readonly HttpClient $httpClient,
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
            // @phpstan-ignore-next-line getStore() is typed to StoreInterface, but the concrete Store always has getBaseUrl()
            $domain = (string) parse_url((string) $this->storeManager->getStore()->getBaseUrl(), PHP_URL_HOST); // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
        } catch (\Throwable) {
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

            $this->httpClient->post($this->config->getLogUrl(), $payload, false);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('MonitoringLogger failed to send event "%s": %s', $message, $e->getMessage())
            );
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
            $line .= ' | ' . $data;
        }

        if ($logLevel === self::LEVEL_ERROR) {
            $this->logger->error($line);
            return;
        }

        $this->logger->info($line);
    }
}
