<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Api;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Config;

/**
 * Yespo REST API client: one method per endpoint the module uses.
 */
class ApiClient implements ApiClientInterface
{
    /**
     * @param HttpClient $httpClient
     * @param Config $config
     */
    public function __construct(
        private readonly HttpClient $httpClient,
        private readonly Config $config
    ) {
    }

    /**
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function getAccountInfo(): array
    {
        return (array) $this->httpClient->get('/api/v1/account/info');
    }

    /**
     * @param string $apiKey
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function validateApiKey(string $apiKey): array
    {
        return $this->httpClient->getWithApiKey('/api/v1/account/info', $apiKey);
    }

    /**
     * @param string $domain
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function registerSiteDomain(string $domain): array
    {
        return $this->httpClient->post('/api/v1/site/domains', ['domain' => $domain]);
    }

    /**
     * @return string
     * @throws ApiException
     */
    public function getSiteScript(): string
    {
        $result = $this->httpClient->get('/api/v1/site/script', [], true);
        return is_string($result) ? $result : '';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function enableWebPushDomain(array $data): array
    {
        try {
            return $this->httpClient->post('/api/v1/site/webpush/domain', $data);
        } catch (ApiException $e) {
            $body   = $this->httpClient->getLastResponseBody();
            $status = $e->getCode();
            $isSuccessHttp = $status >= 200 && $status < 300;
            $alreadyOwned  = stripos($body, 'already in use') !== false
                || stripos($body, 'already registered') !== false;
            $foreignOrg    = preg_match('/(another|different)\s+organi[sz]ation/i', $body) === 1;

            if ($isSuccessHttp && $alreadyOwned && !$foreignOrg) {
                return [
                    'success' => [[
                        'domain'  => (string) ($data['domain'] ?? ''),
                        'message' => $body,
                        'status'  => 'already_registered',
                    ]],
                ];
            }
            throw $e;
        }
    }

    /**
     * @param string $domain
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function getWebPushScript(string $domain): array
    {
        return (array) $this->httpClient->get('/api/v1/site/webpush/script', ['domain' => $domain]);
    }

    /**
     * @return list<array<string, mixed>>
     * @throws ApiException
     */
    public function getDomains(): array
    {
        $result = $this->httpClient->get('/api/v1/site/domains');
        if (!is_array($result) || $result === []) {
            return [];
        }
        return isset($result['domain']) ? [$result] : array_values($result);
    }

    /**
     * @return list<array<string, mixed>>
     * @throws ApiException
     */
    public function getWebPushDomains(): array
    {
        $result  = (array) $this->httpClient->get('/api/v1/site/webpush/domains');
        $domains = $result['domains'] ?? [];
        if (!is_array($domains) || $domains === []) {
            return [];
        }
        return isset($domains['domain']) ? [$domains] : array_values($domains);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function addOrUpdateContact(array $data): array
    {
        return $this->httpClient->post('/api/v1/contact', $data);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function contactsBulkUpdate(array $payload): array
    {
        return $this->httpClient->post('/api/v1/contacts', $payload);
    }

    /**
     * @param string $sessionId
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function getImportSessionStatus(string $sessionId): array
    {
        return (array) $this->httpClient->get('/api/v1/importstatus/' . rawurlencode($sessionId));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function ordersBulkUpdate(array $payload): array
    {
        return $this->httpClient->post('/api/v1/orders', $payload);
    }

    /**
     * @param string $externalCustomerId
     * @param bool $erase
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function deleteContactByExternalId(string $externalCustomerId, bool $erase = true): array
    {
        $params = ['externalCustomerId' => $externalCustomerId];
        if ($erase) {
            $params['erase'] = 'true';
        }

        $result = $this->httpClient->delete('/api/v1/contact', $params, true);

        return is_array($result) ? $result : [];
    }

    /**
     * @return list<array<string, mixed>>
     * @throws ApiException
     */
    public function getAdditionalFields(): array
    {
        $result = $this->httpClient->get('/api/v1/additionalfields');
        return is_array($result) ? array_values($result) : [];
    }

    /**
     * @return list<array<string, mixed>>
     * @throws ApiException
     */
    public function getGroups(): array
    {
        $result = $this->httpClient->get('/api/v1/groups');
        if (!is_array($result)) {
            return [];
        }
        if (isset($result['id']) || isset($result['name'])) {
            $result = [$result];
        }
        return array_values($result);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function sendTrackingEvent(array $payload): array
    {
        return $this->httpClient->post($this->config->getTrackerUrl(), $payload, false);
    }

    /**
     * @param string $url
     * @param array<string, mixed> $body
     * @return void
     * @throws ApiException
     */
    public function postLog(string $url, array $body): void
    {
        $this->httpClient->postLog($url, $body);
    }

    /**
     * @return string
     */
    public function getLastResponseBody(): string
    {
        return $this->httpClient->getLastResponseBody();
    }

    /**
     * @return array<string, mixed>|string
     */
    public function getLastResponseBodyDecoded()
    {
        $body    = $this->httpClient->getLastResponseBody();
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : $body;
    }

    /**
     * @return string
     */
    public function getLastStatusText(): string
    {
        return $this->httpClient->getLastStatusText();
    }
}
