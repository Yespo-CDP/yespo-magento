<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Frontend;

use Yespo\Cdp\Controller\Frontend\Manifest;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Pwa\ManifestBuilder;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class ManifestTest
 * @package Yespo\Cdp\Test\Unit\Controller\Frontend
 */
class ManifestTest extends TestCase
{
    private ResultFactory&MockObject $resultFactory;
    private Config&MockObject $config;
    private ManifestBuilder&MockObject $manifestBuilder;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private Manifest $controller;

    protected function setUp(): void
    {
        $this->resultFactory         = $this->createMock(ResultFactory::class);
        $this->config                = $this->createMock(Config::class);
        $this->manifestBuilder       = $this->createMock(ManifestBuilder::class);
        $this->logger                = $this->createMock(Logger::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);

        $this->controller = new Manifest(
            $this->resultFactory,
            $this->config,
            $this->manifestBuilder,
            $this->logger,
            $this->websiteScopeValidator
        );
    }

    private function makeRaw(): Raw&MockObject
    {
        $raw = $this->createMock(Raw::class);
        $raw->method('setHeader')->willReturnSelf();
        $raw->method('setHttpResponseCode')->willReturnSelf();
        $raw->method('setContents')->willReturnSelf();
        return $raw;
    }

    public function testExecuteReturns404WhenPwaManifestDisabled(): void
    {
        $raw = $this->makeRaw();
        $this->resultFactory->method('create')->willReturn($raw);
        $this->config->method('isPwaManifestEnabled')->willReturn(false);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(true);

        $raw->expects($this->once())->method('setHttpResponseCode')->with(404);
        $this->manifestBuilder->expects($this->never())->method('build');

        $this->controller->execute();
    }

    public function testExecuteReturns404WhenStoreNotAllowed(): void
    {
        $raw = $this->makeRaw();
        $this->resultFactory->method('create')->willReturn($raw);
        $this->config->method('isPwaManifestEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(false);

        $raw->expects($this->once())->method('setHttpResponseCode')->with(404);
        $this->manifestBuilder->expects($this->never())->method('build');

        $this->controller->execute();
    }

    public function testExecuteReturnsBuiltManifestRegardlessOfEnabledFlag(): void
    {
        $raw = $this->makeRaw();
        $this->resultFactory->method('create')->willReturn($raw);
        $this->config->expects($this->never())->method('isEnabled');
        $this->config->method('isPwaManifestEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(true);
        $this->manifestBuilder->method('build')->willReturn(['name' => 'My Store']);

        $raw->expects($this->never())->method('setHttpResponseCode');
        $raw->expects($this->once())->method('setContents')
            ->with($this->stringContains('My Store'))
            ->willReturnSelf();

        $this->controller->execute();
    }

    public function testExecuteReturns500OnBuilderException(): void
    {
        $raw = $this->makeRaw();
        $this->resultFactory->method('create')->willReturn($raw);
        $this->config->method('isPwaManifestEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(true);
        $this->manifestBuilder->method('build')->willThrowException(new \RuntimeException('boom'));

        $raw->expects($this->once())->method('setHttpResponseCode')->with(500);

        $this->controller->execute();
    }
}
