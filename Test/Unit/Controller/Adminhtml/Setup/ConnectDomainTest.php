<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\ConnectDomain;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Session;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConnectDomainTest extends TestCase
{
    private ApiClient&MockObject $apiClient;
    private Config&MockObject $config;
    private WebsiteResolver&MockObject $websiteResolver;
    private JsonFactory&MockObject $resultJsonFactory;
    private ConnectDomain $controller;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getSession')->willReturn($this->createMock(Session::class));

        $this->resultJsonFactory = $this->createMock(JsonFactory::class);
        $this->apiClient         = $this->createMock(ApiClient::class);
        $this->config            = $this->createMock(Config::class);
        $this->websiteResolver   = $this->createMock(WebsiteResolver::class);

        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnSelf();
        $this->resultJsonFactory->method('create')->willReturn($json);

        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->websiteResolver->method('getDomain')->willReturn('shop.example.com');
        // Make the getScript step fail so execute() returns before the success-only session code.
        $this->apiClient->method('getSiteScript')->willThrowException(new ApiException('boom', true, 500));

        $this->controller = new ConnectDomain(
            $context,
            $this->resultJsonFactory,
            $this->apiClient,
            $this->config,
            $this->createMock(WriterInterface::class),
            $this->createMock(TypeListInterface::class),
            $this->websiteResolver,
            $this->createMock(MonitoringLogger::class)
        );
    }

    /**
     * @return void
     */
    public function testRegistersTheDomainWhenNotYetRegistered(): void
    {
        $this->config->method('isDomainRegistered')->willReturn(false);

        $this->apiClient->expects($this->once())->method('registerSiteDomain')->with('shop.example.com')
            ->willReturn(['siteId' => 'S1']);
        $this->apiClient->expects($this->once())->method('getSiteScript');

        $this->controller->execute();
    }

    /**
     * Try again after a getScript failure must NOT re-POST the already-registered domain.
     *
     * @return void
     */
    public function testSkipsTheDomainPostWhenAlreadyRegistered(): void
    {
        $this->config->method('isDomainRegistered')->willReturn(true);

        $this->apiClient->expects($this->never())->method('registerSiteDomain');
        $this->apiClient->expects($this->once())->method('getSiteScript');

        $this->controller->execute();
    }

    /**
     * A blank site script body must be treated as a failed fetch - no config write, no success log.
     *
     * @return void
     */
    public function testBlankSiteScriptIsRejectedInsteadOfBeingPersisted(): void
    {
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getSession')->willReturn($this->createMock(Session::class));

        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnSelf();
        $resultJsonFactory = $this->createMock(JsonFactory::class);
        $resultJsonFactory->method('create')->willReturn($json);

        $config = $this->createMock(Config::class);
        $config->method('getConnectedWebsiteId')->willReturn(1);
        $config->method('isDomainRegistered')->willReturn(true);

        $websiteResolver = $this->createMock(WebsiteResolver::class);
        $websiteResolver->method('getDomain')->willReturn('shop.example.com');

        $apiClient = $this->createMock(ApiClient::class);
        $apiClient->method('getSiteScript')->willReturn("  \n ");
        $apiClient->method('getLastStatusText')->willReturn('200 OK');

        $configWriter = $this->createMock(WriterInterface::class);
        $configWriter->expects($this->never())->method('save');

        $monitoringLogger = $this->createMock(MonitoringLogger::class);
        $monitoringLogger->expects($this->never())->method('logInfo');
        $monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::GET_SCRIPT_FAILED, 'Site script response is empty.', $this->anything());

        $controller = new ConnectDomain(
            $context,
            $resultJsonFactory,
            $apiClient,
            $config,
            $configWriter,
            $this->createMock(TypeListInterface::class),
            $websiteResolver,
            $monitoringLogger
        );

        $controller->execute();
    }
}
