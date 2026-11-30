<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Frontend;

use Yespo\Cdp\Controller\Frontend\Router;
use Yespo\Cdp\Controller\Frontend\ServiceWorker;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\ServiceWorker\Writer as ServiceWorkerWriter;
use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ServiceWorkerTest extends TestCase
{

    private ResultFactory&MockObject $resultFactory;
    private Config&MockObject $config;
    private RequestInterface&MockObject $request;
    private ServiceWorker $controller;

    protected function setUp(): void
    {
        $this->resultFactory = $this->createMock(ResultFactory::class);
        $this->config        = $this->createMock(Config::class);
        $this->request       = $this->createMock(RequestInterface::class);

        $this->request->method('getParam')->with('website_id')->willReturn('5');
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(5);

        $this->controller = new ServiceWorker($this->resultFactory, $this->config, $this->request);
    }

    private function makeRaw(): Raw&MockObject
    {
        $raw = $this->createMock(Raw::class);
        $raw->method('setHeader')->willReturnSelf();
        $raw->method('setHttpResponseCode')->willReturnSelf();
        $raw->method('setContents')->willReturnSelf();
        return $raw;
    }

    public function testExecuteReturnsRawResult(): void
    {
        $raw = $this->makeRaw();
        $this->resultFactory->method('create')->with(ResultFactory::TYPE_RAW)->willReturn($raw);
        $this->config->method('getWebPushSwContentRaw')->willReturn('/* sw content */');

        $result = $this->controller->execute();

        $this->assertSame($raw, $result);
    }

    public function testExecuteSetsJavaScriptContentType(): void
    {
        $raw        = $this->createMock(Raw::class);
        $seenNames  = [];
        $raw->method('setContents')->willReturnSelf();
        $raw->method('setHeader')->willReturnCallback(
            function (string $name) use ($raw, &$seenNames): Raw {
                $seenNames[] = $name;
                return $raw;
            }
        );

        $this->resultFactory->method('create')->willReturn($raw);
        $this->config->method('getWebPushSwContentRaw')->willReturn('/* sw */');

        $this->controller->execute();

        $this->assertContains('Content-Type', $seenNames);
        $this->assertContains('Cache-Control', $seenNames);
    }

    public function testExecuteReturns404WhenNoContentIsStored(): void
    {
        $raw = $this->makeRaw();
        $raw->expects($this->once())->method('setHttpResponseCode')->with(404);
        $raw->expects($this->once())->method('setContents')->with('');

        $this->resultFactory->method('create')->willReturn($raw);
        $this->config->method('getWebPushSwContentRaw')->willReturn('');

        $this->controller->execute();
    }

    public function testExecuteReadsTheDatabaseNotTheConfigCache(): void
    {
        $this->resultFactory->method('create')->willReturn($this->makeRaw());
        $this->config->method('getWebPushSwContentRaw')->willReturn('/* sw */');
        $this->config->expects($this->never())->method('getConnectedWebsiteId');
        $this->config->expects($this->never())->method('getWebPushSwContent');

        $this->controller->execute();
    }

    public function testExecuteUsesRealContentWhenProvided(): void
    {
        $raw = $this->createMock(Raw::class);
        $raw->method('setHeader')->willReturnSelf();
        $raw->expects($this->once())->method('setContents')
            ->with('importScripts("push-worker.js");')
            ->willReturnSelf();

        $this->resultFactory->method('create')->willReturn($raw);
        $this->config->method('getWebPushSwContentRaw')->willReturn('importScripts("push-worker.js");');

        $this->controller->execute();
    }

    public function testExecuteServesContentRegardlessOfEnabledFlag(): void
    {
        $raw = $this->createMock(Raw::class);
        $raw->method('setHeader')->willReturnSelf();
        $raw->expects($this->never())->method('setHttpResponseCode');
        $raw->expects($this->once())->method('setContents')
            ->with('importScripts("push-worker.js");')
            ->willReturnSelf();

        $this->resultFactory->method('create')->willReturn($raw);
        $this->config->expects($this->never())->method('isEnabled');
        $this->config->method('getWebPushSwContentRaw')->willReturn('importScripts("push-worker.js");');

        $this->controller->execute();
    }

    public function testExecuteReturns404WhenNothingConnected(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(null);
        $controller = new ServiceWorker($this->resultFactory, $this->config, $this->request);

        $raw = $this->makeRaw();
        $this->resultFactory->method('create')->willReturn($raw);
        $raw->expects($this->once())->method('setHttpResponseCode')->with(404);
        $this->config->expects($this->never())->method('getWebPushSwContentRaw');

        $controller->execute();
    }

    public function testExecuteReturns404WhenRequestedWebsiteDoesNotMatchConnected(): void
    {
        $this->request = $this->createMock(RequestInterface::class);
        $this->request->method('getParam')->with('website_id')->willReturn('7');
        $controller = new ServiceWorker($this->resultFactory, $this->config, $this->request);

        $raw = $this->makeRaw();
        $this->resultFactory->method('create')->willReturn($raw);
        $raw->expects($this->once())->method('setHttpResponseCode')->with(404);
        $this->config->expects($this->never())->method('getWebPushSwContentRaw');

        $controller->execute();
    }

    private ServiceWorkerWriter&MockObject $serviceWorkerWriter;

    private function makeRouter(): Router
    {
        $actionFactory = $this->createMock(ActionFactory::class);
        $actionFactory->method('create')->with(ServiceWorker::class)
            ->willReturn($this->createMock(ActionInterface::class));
        $this->serviceWorkerWriter = $this->createMock(ServiceWorkerWriter::class);
        $this->serviceWorkerWriter->method('matchWebsiteId')->willReturnCallback(
            static function (string $fileName): ?int {
                return preg_match('/^push-yespo-sw-(\d+)\.js$/', $fileName, $m) === 1 ? (int) $m[1] : null;
            }
        );
        return new Router($actionFactory, $this->serviceWorkerWriter);
    }

    public function testRouterMatchesWebsiteScopedSwPathAndSetsWebsiteIdParam(): void
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getPathInfo')->willReturn('/push-yespo-sw-5.js');
        $request->expects($this->once())->method('setParams')->with(['website_id' => 5]);

        $result = $this->makeRouter()->match($request);

        $this->assertNotNull($result);
    }

    public function testRouterReturnsNullForUnrelatedPaths(): void
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getPathInfo')->willReturn('/catalog/product/view');

        $result = $this->makeRouter()->match($request);

        $this->assertNull($result);
    }

    public function testRouterReturnsNullForLegacyUnscopedSwPath(): void
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getPathInfo')->willReturn('/push-yespo-sw.js');

        $result = $this->makeRouter()->match($request);

        $this->assertNull($result);
    }

    public function testRouterReturnsNullForNonHttpRequest(): void
    {
        $request = $this->createMock(RequestInterface::class);

        $result = $this->makeRouter()->match($request);

        $this->assertNull($result);
    }
}
