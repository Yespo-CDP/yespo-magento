<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Api;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Api\HttpClient;
use Yespo\Cdp\Model\Config;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ApiClientTest extends TestCase
{
    private HttpClient&MockObject $httpClient;
    private Config&MockObject $config;
    private ApiClient $apiClient;

    protected function setUp(): void
    {
        $this->httpClient = $this->createMock(HttpClient::class);
        $this->config     = $this->createMock(Config::class);
        $this->apiClient  = new ApiClient($this->httpClient, $this->config);
    }

    public function testGetAccountInfoCallsCorrectEndpoint(): void
    {
        $this->httpClient->expects($this->once())->method('get')
            ->with('/api/v1/account/info')
            ->willReturn(['name' => 'Test Org']);

        $result = $this->apiClient->getAccountInfo();
        $this->assertSame(['name' => 'Test Org'], $result);
    }

    public function testValidateApiKeyAsksAccountInfoWithTheGivenKey(): void
    {
        $this->httpClient->expects($this->once())->method('getWithApiKey')
            ->with('/api/v1/account/info', 'typed-key')
            ->willReturn(['orgId' => 7]);
        $this->httpClient->expects($this->never())->method('get');

        $this->assertSame(['orgId' => 7], $this->apiClient->validateApiKey('typed-key'));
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

    /**
     * @return void
     */
    public function testEnableWebPushDomainRethrowsAnotherOrganizationConflict(): void
    {
        $data = ['domain' => 'example.com', 'serviceWorkerName' => 'push-yespo-sw.js'];
        $this->httpClient->expects($this->once())->method('post')
            ->with('/api/v1/site/webpush/domain', $data)
            ->willThrowException(new ApiException('Yespo API error: HTTP 400', false, 400));
        $this->httpClient->method('getLastResponseBody')
            ->willReturn('Domain is already in use by another organization');

        $this->expectException(ApiException::class);
        $this->apiClient->enableWebPushDomain($data);
    }

    /**
     * @return void
     */
    public function testEnableWebPushDomainDoesNotNormalizeForeignOrgTextOnHttp200(): void
    {
        $data = ['domain' => 'example.com', 'serviceWorkerName' => 'push-yespo-sw.js'];
        $this->httpClient->expects($this->once())->method('post')
            ->with('/api/v1/site/webpush/domain', $data)
            ->willThrowException(new ApiException('Yespo API returned invalid JSON', true, 200));
        $this->httpClient->method('getLastResponseBody')
            ->willReturn('Domain already registered in another organisation');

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

    /**
     * @return void
     * @throws ApiException
     */
    public function testAddOrUpdateContactPostsToContactEndpoint(): void
    {
        $data = ['externalCustomerId' => '5', 'email' => 'john@example.com'];
        $this->httpClient->expects($this->once())->method('post')
            ->with('/api/v1/contact', $data)
            ->willReturn(['success' => true]);

        $result = $this->apiClient->addOrUpdateContact($data);
        $this->assertSame(['success' => true], $result);
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testContactsBulkUpdatePostsToContactsEndpoint(): void
    {
        $payload = ['contacts' => [['externalCustomerId' => '5']], 'dedupeOn' => 'externalCustomerId'];
        $this->httpClient->expects($this->once())->method('post')
            ->with('/api/v1/contacts', $payload)
            ->willReturn(['asyncSessionId' => 'abc-123']);

        $result = $this->apiClient->contactsBulkUpdate($payload);
        $this->assertSame(['asyncSessionId' => 'abc-123'], $result);
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetImportSessionStatusAppendsSessionIdToPath(): void
    {
        $this->httpClient->expects($this->once())->method('get')
            ->with('/api/v1/importstatus/abc-123')
            ->willReturn(['status' => 'FINISHED', 'totalCount' => 10]);

        $result = $this->apiClient->getImportSessionStatus('abc-123');
        $this->assertSame(['status' => 'FINISHED', 'totalCount' => 10], $result);
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetImportSessionStatusEncodesTheSessionId(): void
    {
        $this->httpClient->expects($this->once())->method('get')
            ->with('/api/v1/importstatus/..%2Faccount%2Finfo%3Fx%3D1')
            ->willReturn([]);

        $this->apiClient->getImportSessionStatus('../account/info?x=1');
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testDeleteContactByExternalIdSendsEraseTrueByDefault(): void
    {
        $this->httpClient->expects($this->once())->method('delete')
            ->with('/api/v1/contact', ['externalCustomerId' => '5', 'erase' => 'true'], true)
            ->willReturn(['success' => true]);

        $result = $this->apiClient->deleteContactByExternalId('5');
        $this->assertSame(['success' => true], $result);
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testDeleteContactByExternalIdOmitsEraseParamForStandardDeletion(): void
    {
        $this->httpClient->expects($this->once())->method('delete')
            ->with('/api/v1/contact', ['externalCustomerId' => '5'], true)
            ->willReturn(['success' => true]);

        $this->apiClient->deleteContactByExternalId('5', false);
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetAdditionalFieldsReturnsArrayValuesOfRawArray(): void
    {
        $this->httpClient->expects($this->once())->method('get')
            ->with('/api/v1/additionalfields')
            ->willReturn([5 => ['name' => 'List One'], 9 => ['name' => 'List Two']]);

        $result = $this->apiClient->getAdditionalFields();

        $this->assertSame(
            [
                ['name' => 'List One'],
                ['name' => 'List Two'],
            ],
            $result
        );
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetAdditionalFieldsReturnsEmptyArrayWhenResultIsNotArray(): void
    {
        $this->httpClient->method('get')->willReturn('not an array');

        $this->assertSame([], $this->apiClient->getAdditionalFields());
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetGroupsReturnsArrayValuesForArrayOfGroups(): void
    {
        $this->httpClient->expects($this->once())->method('get')
            ->with('/api/v1/groups')
            ->willReturn([3 => ['id' => 1, 'name' => 'VIP'], 7 => ['id' => 2, 'name' => 'Newsletter']]);

        $result = $this->apiClient->getGroups();

        $this->assertSame(
            [
                ['id' => 1, 'name' => 'VIP'],
                ['id' => 2, 'name' => 'Newsletter'],
            ],
            $result
        );
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetGroupsNormalizesSingleBareObjectToOneItemList(): void
    {
        $this->httpClient->method('get')->willReturn(['id' => 1, 'name' => 'VIP']);

        $result = $this->apiClient->getGroups();

        $this->assertSame([['id' => 1, 'name' => 'VIP']], $result);
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetGroupsReturnsEmptyArrayWhenResultIsNotArray(): void
    {
        $this->httpClient->method('get')->willReturn('not an array');

        $this->assertSame([], $this->apiClient->getGroups());
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testSendTrackingEventPostsToTrackerUrlWithoutAuth(): void
    {
        $this->config->method('getTrackerUrl')->willReturn('https://tracker.yespo.io/api/v2');
        $payload = ['GeneralInfo' => ['eventName' => 'ProductPage']];

        $this->httpClient->expects($this->once())->method('post')
            ->with('https://tracker.yespo.io/api/v2', $payload, false)
            ->willReturn([]);

        $this->assertSame([], $this->apiClient->sendTrackingEvent($payload));
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetDomainsReturnsTheDocumentedList(): void
    {
        $this->httpClient->expects($this->once())->method('get')->with('/api/v1/site/domains')->willReturn([
            ['domain' => 'shop.example.com', 'siteId' => 'S1'],
            ['domain' => 'blog.example.com', 'siteId' => 'S2'],
        ]);

        $this->assertSame([
            ['domain' => 'shop.example.com', 'siteId' => 'S1'],
            ['domain' => 'blog.example.com', 'siteId' => 'S2'],
        ], $this->apiClient->getDomains());
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetDomainsWrapsASingleBareObject(): void
    {
        $this->httpClient->method('get')->willReturn(['domain' => 'shop.example.com', 'siteId' => 'S1']);

        $this->assertSame([['domain' => 'shop.example.com', 'siteId' => 'S1']], $this->apiClient->getDomains());
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetDomainsReturnsAnEmptyListForAnEmptyResponse(): void
    {
        $this->httpClient->method('get')->willReturn([]);

        $this->assertSame([], $this->apiClient->getDomains());
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetDomainsReindexesAKeyedResponse(): void
    {
        $this->httpClient->method('get')->willReturn([3 => ['domain' => 'shop.example.com']]);

        $this->assertSame([['domain' => 'shop.example.com']], $this->apiClient->getDomains());
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetWebPushDomainsReturnsTheDocumentedDomainsList(): void
    {
        $domain = [
            'domain'             => 'shop.example.com',
            'serviceWorkerName'  => 'push-yespo-sw.js',
            'serviceWorkerPath'  => '/',
            'serviceWorkerScope' => '/',
        ];
        $this->httpClient->expects($this->once())->method('get')->with('/api/v1/site/webpush/domains')
            ->willReturn(['domains' => [$domain]]);

        $this->assertSame([$domain], $this->apiClient->getWebPushDomains());
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetWebPushDomainsWrapsASingleBareObject(): void
    {
        $this->httpClient->method('get')->willReturn(['domains' => ['domain' => 'shop.example.com']]);

        $this->assertSame([['domain' => 'shop.example.com']], $this->apiClient->getWebPushDomains());
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testGetWebPushDomainsReturnsAnEmptyListWhenTheKeyIsMissingEmptyOrNotAList(): void
    {
        foreach ([[], ['domains' => []], ['domains' => 'shop.example.com'], ['other' => [['domain' => 'x']]]] as $response) {
            $httpClient = $this->createMock(HttpClient::class);
            $httpClient->method('get')->willReturn($response);

            $this->assertSame([], (new ApiClient($httpClient, $this->config))->getWebPushDomains());
        }
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testDomainListFailuresPropagate(): void
    {
        $this->httpClient->method('get')->willThrowException(new ApiException('HTTP 503', true, 503));

        $this->expectException(ApiException::class);
        $this->apiClient->getWebPushDomains();
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testOrdersBulkUpdatePostsToOrdersEndpointAndReturnsTheResponse(): void
    {
        $payload  = ['orders' => [['externalOrderId' => '100000001']]];
        $response = ['failedOrders' => [['order' => ['externalOrderId' => '100000001'], 'error' => 'Invalid date']]];
        $this->httpClient->expects($this->once())->method('post')->with('/api/v1/orders', $payload)
            ->willReturn($response);

        $this->assertSame($response, $this->apiClient->ordersBulkUpdate($payload));
    }

    /**
     * @return void
     * @throws ApiException
     */
    public function testDeleteContactByExternalIdTreatsARawBodyAsAnEmptyResult(): void
    {
        $this->httpClient->method('delete')->willReturn('');

        $this->assertSame([], $this->apiClient->deleteContactByExternalId('42'));
    }
}
