<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Api;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Api\HttpClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class ApiClientTest
 * @package Yespo\Cdp\Test\Unit\Model\Api
 */
class ApiClientTest extends TestCase
{
    private HttpClient&MockObject $httpClient;
    private ApiClient $apiClient;

    protected function setUp(): void
    {
        $this->httpClient = $this->createMock(HttpClient::class);
        $this->apiClient  = new ApiClient($this->httpClient);
    }

    public function testGetAccountInfoCallsCorrectEndpoint(): void
    {
        $this->httpClient->expects($this->once())->method('get')
            ->with('/api/v1/account/info')
            ->willReturn(['name' => 'Test Org']);

        $result = $this->apiClient->getAccountInfo();
        $this->assertSame(['name' => 'Test Org'], $result);
    }

    public function testRegisterSiteDomainPostsDomain(): void
    {
        $this->httpClient->expects($this->once())->method('post')
            ->with('/api/v1/site/domains', ['domain' => 'example.com'])
            ->willReturn(['siteId' => 'ABC123']);

        $result = $this->apiClient->registerSiteDomain('example.com');
        $this->assertSame(['siteId' => 'ABC123'], $result);
    }

    public function testGetSiteScriptReturnsRawString(): void
    {
        $this->httpClient->expects($this->once())->method('get')
            ->with('/api/v1/site/script', [], true)
            ->willReturn('<script>window.eS=...</script>');

        $result = $this->apiClient->getSiteScript();
        $this->assertSame('<script>window.eS=...</script>', $result);
    }

    public function testGetSiteScriptReturnsEmptyStringWhenArrayReceived(): void
    {
        $this->httpClient->method('get')->willReturn([]);
        $result = $this->apiClient->getSiteScript();
        $this->assertSame('', $result);
    }

    public function testEnableWebPushDomainPostsData(): void
    {
        $data = ['domain' => 'example.com', 'serviceWorkerName' => 'push-yespo-sw.js'];
        $this->httpClient->expects($this->once())->method('post')
            ->with('/api/v1/site/webpush/domain', $data)
            ->willReturn(['success' => true]);

        $this->apiClient->enableWebPushDomain($data);
    }

    /**
     * @return void
     */
    public function testEnableWebPushDomainNormalizesAlreadyInUseQuirkToSuccess(): void
    {
        $data = ['domain' => 'example.com', 'serviceWorkerName' => 'push-yespo-sw.js'];
        $this->httpClient->expects($this->once())->method('post')
            ->with('/api/v1/site/webpush/domain', $data)
            ->willThrowException(new ApiException('Yespo API returned invalid JSON', true, 200));
        $this->httpClient->method('getLastResponseBody')->willReturn('Domain already in use');

        $result = $this->apiClient->enableWebPushDomain($data);

        $this->assertArrayNotHasKey('errors', $result);
        $this->assertSame('example.com', $result['success'][0]['domain']);
    }


    public function testEnableWebPushDomainRethrowsUnrelatedApiException(): void
    {
        $data = ['domain' => 'example.com', 'serviceWorkerName' => 'push-yespo-sw.js'];
        $exception = new ApiException('Yespo API error: HTTP 500', true, 500);
        $this->httpClient->expects($this->once())->method('post')
            ->with('/api/v1/site/webpush/domain', $data)
            ->willThrowException($exception);
        $this->httpClient->method('getLastResponseBody')->willReturn('Internal Server Error');

        $this->expectException(ApiException::class);
        $this->apiClient->enableWebPushDomain($data);
    }

    public function testGetWebPushScriptPassesDomainAsParam(): void
    {
        $this->httpClient->expects($this->once())->method('get')
            ->with('/api/v1/site/webpush/script', ['domain' => 'example.com'])
            ->willReturn(['script' => '<script>...</script>', 'serviceWorker' => 'sw content']);

        $result = $this->apiClient->getWebPushScript('example.com');
        $this->assertArrayHasKey('script', $result);
    }

    public function testGetAccountInfoPropagatesApiException(): void
    {
        $this->httpClient->method('get')->willThrowException(new ApiException('error', false, 401));
        $this->expectException(ApiException::class);
        $this->apiClient->getAccountInfo();
    }

    /**
     * @return void
     */
    public function testGetLastResponseBodyDelegatesToHttpClient(): void
    {
        $this->httpClient->method('getLastResponseBody')->willReturn('{"orgId":123}');

        $this->assertSame('{"orgId":123}', $this->apiClient->getLastResponseBody());
    }

    /**
     * @return void
     */
    public function testGetLastStatusTextDelegatesToHttpClient(): void
    {
        $this->httpClient->method('getLastStatusText')->willReturn('400 Bad Request');

        $this->assertSame('400 Bad Request', $this->apiClient->getLastStatusText());
    }

    /**
     * @return void
     */
    public function testGetLastResponseBodyDecodedReturnsArrayForValidJson(): void
    {
        $this->httpClient->method('getLastResponseBody')->willReturn('{"result":"Invalid domain name"}');

        $this->assertSame(
            ['result' => 'Invalid domain name'],
            $this->apiClient->getLastResponseBodyDecoded()
        );
    }

    /**
     * @return void
     */
    public function testGetLastResponseBodyDecodedFallsBackToRawStringForNonJson(): void
    {
        $this->httpClient->method('getLastResponseBody')->willReturn('not json');

        $this->assertSame('not json', $this->apiClient->getLastResponseBodyDecoded());
    }
}
