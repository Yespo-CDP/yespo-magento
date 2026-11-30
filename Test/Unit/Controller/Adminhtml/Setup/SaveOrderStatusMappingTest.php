<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\SaveOrderStatusMapping;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Magento\Backend\App\Action\Context;
use Magento\Config\Model\Config as CoreConfig;
use Magento\Config\Model\Config\Factory as ConfigFactory;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Saving the order status mapping from the admin page.
 */
class SaveOrderStatusMappingTest extends TestCase
{
    private RequestInterface&MockObject $request;
    private ConfigFactory&MockObject $configFactory;
    private Config&MockObject $config;
    private Logger&MockObject $logger;
    private SaveOrderStatusMapping $controller;

    /**
     * @var array<string, mixed>
     */
    private array $answer = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->request = $this->createMock(RequestInterface::class);
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getRequest')->willReturn($this->request);
        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnCallback(function (array $data) use ($json): Json {
            $this->answer = $data;
            return $json;
        });
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($json);
        $this->configFactory = $this->createMock(ConfigFactory::class);
        $this->config = $this->createMock(Config::class);
        $this->logger = $this->createMock(Logger::class);

        $this->controller = new SaveOrderStatusMapping(
            $context,
            $jsonFactory,
            $this->configFactory,
            $this->config,
            $this->logger
        );
    }

    /**
     * @return void
     */
    public function testSavesThroughTheCoreConfigAndAnswersWithWhatIsStored(): void
    {
        $this->request->method('getParam')->with('mapping')->willReturn(['pending' => 'DELIVERED', 'custom' => '']);
        $core = $this->createMock(CoreConfig::class);
        $core->expects($this->once())->method('save');
        $this->configFactory->expects($this->once())->method('create')->with(['data' => [
            'section' => 'yespo_cdp_orders',
            'website' => null,
            'store'   => null,
            'groups'  => ['sync' => ['fields' => ['order_status_mapping' => ['value' => [
                'pending' => ['magento_status' => 'pending', 'yespo_status' => 'DELIVERED'],
                'custom'  => ['magento_status' => 'custom', 'yespo_status' => ''],
            ]]]]],
        ]])->willReturn($core);
        $this->config->method('getOrderStatusMapping')->willReturn(['pending' => 'DELIVERED']);
        $this->config->method('isDataSyncLockedRaw')->willReturn(true);

        $this->controller->execute();

        $this->assertTrue($this->answer['success']);
        $this->assertTrue($this->answer['locked']);
        $this->assertEquals((object) ['pending' => 'DELIVERED'], $this->answer['mapping']);
    }

    /**
     * @return void
     */
    public function testAFailedSaveIsLoggedAndReported(): void
    {
        $this->request->method('getParam')->willReturn(['pending' => 'DELIVERED']);
        $core = $this->createMock(CoreConfig::class);
        $core->method('save')->willThrowException(new \RuntimeException('db down'));
        $this->configFactory->method('create')->willReturn($core);
        $this->logger->expects($this->once())->method('error');

        $this->controller->execute();

        $this->assertSame(['success' => false], $this->answer);
    }

    /**
     * An empty request must not wipe the stored mapping
     *
     * @return void
     */
    public function testNothingIsSavedWithoutAMapping(): void
    {
        $this->request->method('getParam')->willReturn(null);
        $this->configFactory->expects($this->never())->method('create');

        $this->controller->execute();

        $this->assertSame(['success' => false], $this->answer);
    }
}
