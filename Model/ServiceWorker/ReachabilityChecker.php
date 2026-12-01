<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\ServiceWorker;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Api\CurlClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\WebsiteResolver;

/**
 * Checks that the storefront serves the Web Push service worker at its public path.
 */
class ReachabilityChecker
{
    /**
     * @param CurlClientInterface $curl
     * @param WebsiteResolver $websiteResolver
     * @param Config $config
     * @param Logger $logger
     */
    public function __construct(
        private readonly CurlClientInterface $curl,
        private readonly WebsiteResolver $websiteResolver,
        private readonly Config $config,
        private readonly Logger $logger
    ) {
    }

    /**
     * '' when served, otherwise the reason.
     *
     * @param int $websiteId
     * @param string $fileName
     * @param string $expectedContent
     * @return string
     */
    public function check(int $websiteId, string $fileName, string $expectedContent): string
    {
        $baseUrl = $this->websiteResolver->getSecureBaseUrl($websiteId);
        if ($baseUrl === '') {
            return 'the storefront base URL could not be resolved';
        }

        $url      = rtrim($baseUrl, '/') . '/' . $fileName;
        $response = $this->curl->request(
            'GET',
            $url,
            ['Accept' => '*/*'],
            ['timeout' => $this->config->getHttpTimeout(), 'connect_timeout' => $this->config->getHttpConnectTimeout()]
        );

        if ($response->isTransportError()) {
            $reason = sprintf('%s is not reachable: %s', $url, $response->error);
        } elseif ($response->status !== 200) {
            $reason = sprintf('%s answered HTTP %d', $url, $response->status);
        } elseif (trim($response->body) !== trim($expectedContent)) {
            $reason = sprintf('%s does not serve the stored service worker', $url);
        } else {
            return '';
        }

        $this->logger->warning('Yespo CDP: service worker check failed - ' . $reason);

        return $reason;
    }
}
