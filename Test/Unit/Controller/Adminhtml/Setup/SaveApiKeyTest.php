<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\SaveApiKey;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SaveApiKeyTest extends TestCase
{
    private JsonFactory&MockObject $resultJsonFactory;
    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private WriterInterface&MockObject $configWriter;
    private TypeListInterface&MockObject $cacheTypeList;
    private ReinitableConfigInterface&MockObject $reinitableConfig;
    private EncryptorInterface&MockObject $encryptor;
    private MonitoringLogger&MockObject $monitoringLogger;
    private StoreManagerInterface&MockObject $storeManager;
    private RequestInterface&MockObject $request;
    private SaveApiKey $controller;

    protected function setUp(): void
    {
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $this->request = $this->createMock(RequestInterface::class);
        $context->method('getRequest')->willReturn($this->request);

        $this->resultJsonFactory = $this->createMock(JsonFactory::class);
        $this->apiClient         = $this->createMock(ApiClientInterface::class);
        $this->config            = $this->createMock(Config::class);
        $this->configWriter      = $this->createMock(WriterInterface::class);
        $this->cacheTypeList     = $this->createMock(TypeListInterface::class);
        $this->reinitableConfig  = $this->createMock(ReinitableConfigInterface::class);
        $this->encryptor         = $this->createMock(EncryptorInterface::class);
        $this->monitoringLogger  = $this->createMock(MonitoringLogger::class);
        $this->storeManager      = $this->createMock(StoreManagerInterface::class);

        $this->encryptor->method('encrypt')->willReturnCallback(static fn (string $v): string => 'enc:' . $v);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(null);
        $this->storeManager->method('getWebsites')->willReturn([1 => $this->makeWebsite(1)]);

        $this->controller = new SaveApiKey(
            $context,
            $this->resultJsonFactory,
            $this->apiClient,
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->reinitableConfig,
            $this->encryptor,
            $this->monitoringLogger,
            $this->storeManager
        );
    }

    private function makeWebsite(int $id): WebsiteInterface&MockObject
    {
        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getId')->willReturn($id);
        return $website;
    }

    private function makeJson(): Json&MockObject
    {
        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnSelf();
        $this->resultJsonFactory->method('create')->willReturn($json);
        return $json;
    }

    public function testExecuteReturnsErrorWhenKeyEmpty(): void
    {
        $json = $this->makeJson();
        $this->request->method('getParam')->with('api_key')->willReturn('');

        $json->expects($this->once())->method('setData')
            ->with(['success' => false, 'error' => 'API key is required.']);

        $this->controller->execute();
    }

    public function testExecuteRejectsWhenAlreadyConnected(): void
    {
        $json = $this->makeJson();
        $this->request->method('getParam')->with('api_key')->willReturn('new-key');
        $this->config = $this->createMock(Config::class);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);

        $controller = $this->rebuildControllerWithConfig($this->config);

        $this->apiClient->expects($this->never())->method('getAccountInfo');
        $json->expects($this->once())->method('setData')->with([
            'success' => false,
            'error'   => 'Already connected. Select "Disable integration" first to connect a different key or Website.',
        ]);

        $controller->execute();
    }

    public function testExecuteRequiresStoreWhenMultipleWebsites(): void
    {
        $json = $this->makeJson();
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key): string => $key === 'api_key' ? 'new-key' : ''
        );
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->storeManager->method('getWebsites')->willReturn([1 => $this->makeWebsite(1), 2 => $this->makeWebsite(2)]);

        $controller = $this->rebuildControllerWithStoreManager($this->storeManager);

        $this->apiClient->expects($this->never())->method('getAccountInfo');
        $json->expects($this->once())->method('setData')
            ->with(['success' => false, 'error' => 'Store is required.']);

        $controller->execute();
    }

    public function testExecuteAutoSelectsSoleWebsite(): void
    {
        $this->makeJson();
        $this->request->method('getParam')->with('api_key')->willReturn('new-key');
        $this->apiClient->method('getAccountInfo')->willReturn(['orgId' => '1', 'organisationName' => 'Acme']);

        $savedPaths = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$savedPaths): void {
                $savedPaths[$path] = $value;
            }
        );

        $this->controller->execute();

        $this->assertSame('1', $savedPaths['yespo_cdp/integration/enabled']);
        $this->assertSame('1', $savedPaths['yespo_cdp/integration/connected_website_id']);
    }

    public function testExecuteSavesSelectedWebsiteWhenMultipleWebsites(): void
    {
        $this->makeJson();
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key): string => $key === 'api_key' ? 'new-key' : '2'
        );
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->storeManager->method('getWebsites')->willReturn([1 => $this->makeWebsite(1), 2 => $this->makeWebsite(2)]);
        $controller = $this->rebuildControllerWithStoreManager($this->storeManager);

        $this->apiClient->method('getAccountInfo')->willReturn(['orgId' => '1', 'organisationName' => 'Acme']);

        $savedPaths = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$savedPaths): void {
                $savedPaths[$path] = $value;
            }
        );

        $controller->execute();

        $this->assertSame('2', $savedPaths['yespo_cdp/integration/connected_website_id']);
    }

    public function testExecuteReturns401SpecificErrorAndDoesNotMarkRetryable(): void
    {
        $json = $this->makeJson();
        $this->request->method('getParam')->with('api_key')->willReturn('bad-key');
        $this->apiClient->method('getAccountInfo')->willThrowException(new ApiException('Unauthorized', false, 401));

        $deletedPaths = [];
        $this->configWriter->expects($this->exactly(8))->method('delete')->willReturnCallback(
            function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            }
        );
        $json->expects($this->once())->method('setData')->with([
            'success'   => false,
            'error'     => 'Invalid API key. Try again using a valid API key with Full access permissions.',
            'retryable' => false,
        ]);

        $this->controller->execute();

        $this->assertContains('yespo_cdp/integration/api_key', $deletedPaths);
        $this->assertContains('yespo_cdp/integration/connected_website_id', $deletedPaths);
        $this->assertContains('yespo_cdp/integration/disabled_reason', $deletedPaths);
        $this->assertContains('yespo_cdp_options/advanced/connection_failure_count', $deletedPaths);
        $this->assertContains('yespo_cdp_options/advanced/connection_failure_since', $deletedPaths);
    }

    public function testExecuteReturnsGenericErrorAndForwardsRetryableOnOtherApiException(): void
    {
        $json = $this->makeJson();
        $this->request->method('getParam')->with('api_key')->willReturn('bad-key');
        $this->apiClient->method('getAccountInfo')->willThrowException(new ApiException('Server error', true, 500));

        $this->configWriter->expects($this->exactly(8))->method('delete');
        $json->expects($this->once())->method('setData')->with([
            'success'   => false,
            'error'     => 'API key validation failed. Please check the key and try again.',
            'retryable' => true,
        ]);

        $this->controller->execute();
    }

    /**
     * @param Config&MockObject $config
     * @return SaveApiKey
     */
    private function rebuildControllerWithConfig(Config&MockObject $config): SaveApiKey
    {
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getRequest')->willReturn($this->request);

        return new SaveApiKey(
            $context,
            $this->resultJsonFactory,
            $this->apiClient,
            $config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->reinitableConfig,
            $this->encryptor,
            $this->monitoringLogger,
            $this->storeManager
        );
    }

    /**
     * @param StoreManagerInterface&MockObject $storeManager
     * @return SaveApiKey
     */
    private function rebuildControllerWithStoreManager(StoreManagerInterface&MockObject $storeManager): SaveApiKey
    {
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getRequest')->willReturn($this->request);

        return new SaveApiKey(
            $context,
            $this->resultJsonFactory,
            $this->apiClient,
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->reinitableConfig,
            $this->encryptor,
            $this->monitoringLogger,
            $storeManager
        );
    }
}
