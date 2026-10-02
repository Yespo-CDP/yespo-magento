<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\ConnectWebPush;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\ServiceWorker\Writer as ServiceWorkerWriter;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Session;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConnectWebPushTest extends TestCase
{
    private ApiClient&MockObject $apiClient;
    private Config&MockObject $config;
    private WriterInterface&MockObject $configWriter;
    private ConnectWebPush $controller;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getSession')->willReturn($this->createMock(Session::class));

        $resultJsonFactory     = $this->createMock(JsonFactory::class);
        $this->apiClient       = $this->createMock(ApiClient::class);
        $this->config          = $this->createMock(Config::class);
        $this->configWriter    = $this->createMock(WriterInterface::class);
        $websiteResolver       = $this->createMock(WebsiteResolver::class);
        $serviceWorkerWriter   = $this->createMock(ServiceWorkerWriter::class);

        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnSelf();
        $resultJsonFactory->method('create')->willReturn($json);

        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $websiteResolver->method('getDomain')->willReturn('shop.example.com');
        $serviceWorkerWriter->method('fileName')->willReturn('push-yespo-sw.js');
        // Make the getScript step fail so execute() returns before the success-only session code.
        $this->apiClient->method('getWebPushScript')->willThrowException(new ApiException('boom', true, 500));

        $this->controller = new ConnectWebPush(
            $context,
            $resultJsonFactory,
            $this->apiClient,
            $this->config,
            $this->configWriter,
            $this->createMock(TypeListInterface::class),
            $websiteResolver,
            $serviceWorkerWriter,
            $this->createMock(MonitoringLogger::class)
        );
    }

    /**
     * @return void
     */
    public function testRegistersTheWebPushDomainAndFlagsItWhenNotYetCreated(): void
    {
        $this->config->method('isWebPushDomainCreated')->willReturn(false);
        $this->apiClient->expects($this->once())->method('enableWebPushDomain')->willReturn(['errors' => []]);
        $this->configWriter->expects($this->atLeastOnce())->method('save')->with(
            'yespo_cdp/integration/webpush_domain_created',
            '1',
            'default',
            0
        );
        $this->apiClient->expects($this->once())->method('getWebPushScript');

        $this->controller->execute();
    }

    /**
     * Try again after a later step failed must NOT re-POST the already-registered Web Push domain.
     *
     * @return void
     */
    public function testSkipsTheWebPushDomainPostWhenAlreadyCreated(): void
    {
        $this->config->method('isWebPushDomainCreated')->willReturn(true);

        $this->apiClient->expects($this->never())->method('enableWebPushDomain');
        $this->apiClient->expects($this->once())->method('getWebPushScript');

        $this->controller->execute();
    }
}
