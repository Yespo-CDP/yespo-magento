<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Api;

use Yespo\Cdp\Exception\ApiException;

/**
 * Yespo REST API client: one method per endpoint the module uses.
 */
interface ApiClientInterface
{
    /**
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function getAccountInfo(): array;

    /**
     * @param string $apiKey
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function validateApiKey(string $apiKey): array;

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
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function addOrUpdateContact(array $data): array;

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function contactsBulkUpdate(array $payload): array;

    /**
     * @param string $sessionId
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function getImportSessionStatus(string $sessionId): array;

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function ordersBulkUpdate(array $payload): array;

    /**
     * @param string $externalCustomerId
     * @param bool $erase
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function deleteContactByExternalId(string $externalCustomerId, bool $erase = true): array;

    /**
     * @return list<array<string, mixed>>
     * @throws ApiException
     */
    public function getAdditionalFields(): array;

    /**
     * @return list<array<string, mixed>>
     * @throws ApiException
     */
    public function getGroups(): array;

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function sendTrackingEvent(array $payload): array;

    /**
     * @param string $url
     * @param array<string, mixed> $body
     * @return void
     * @throws ApiException
     */
    public function postLog(string $url, array $body): void;

    /**
     * @return string
     */
    public function getLastResponseBody(): string;

    /**
     * @return array<string, mixed>|string
     */
    public function getLastResponseBodyDecoded();

    /**
     * @return string
     */
    public function getLastStatusText(): string;
}
