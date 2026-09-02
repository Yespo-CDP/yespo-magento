<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Api;

use Yespo\Cdp\Exception\ApiException;

/**
 * Low-level REST API client.
 */
interface ApiClientInterface
{
    /**
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function getAccountInfo(): array;

    /**
     * @param string $domain
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function registerSiteDomain(string $domain): array;

    /**
     * @return string
     * @throws ApiException
     */
    public function getSiteScript(): string;

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function enableWebPushDomain(array $data): array;

    /**
     * @param string $domain
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function getWebPushScript(string $domain): array;

    /**
     * @return list<array<string, mixed>>
     * @throws ApiException
     */
    public function getDomains(): array;

    /**
     * @return list<array<string, mixed>>
     * @throws ApiException
     */
    public function getWebPushDomains(): array;

    /**
     * @param string $domain
     * @return void
     * @throws ApiException
     */
    public function deleteWebPushDomain(string $domain): void;

    /**
     * @return string
     */
    public function getLastResponseBody(): string;

    /**
     * @return array<string, mixed>|string
     */
    public function getLastResponseBodyDecoded(): array|string;

    /**
     * @return string
     */
    public function getLastStatusText(): string;
}
