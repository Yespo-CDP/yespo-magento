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

    /**
     * A genuine ownership conflict comes back as a real HTTP error status - rethrow it.
     *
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
     * Belt-and-braces: even if the conflict were returned as HTTP 2xx text, the wording marks
     * it as another organization's domain and must not be normalized to success.
     *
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
}
