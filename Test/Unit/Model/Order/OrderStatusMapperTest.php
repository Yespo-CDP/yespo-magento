<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Order;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Order\OrderStatusMapper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OrderStatusMapperTest extends TestCase
{
    private Config&MockObject $config;
    private OrderStatusMapper $mapper;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->mapper = new OrderStatusMapper($this->config);
    }

    /**
     * @return void
     */
    public function testResolveUsesTheBuiltInDefaultMapping(): void
    {
        $this->config->method('getOrderStatusMapping')->willReturn([
            'pending'         => Config::ORDER_STATUS_INITIALIZED,
            'pending_payment' => Config::ORDER_STATUS_INITIALIZED,
            'holded'          => Config::ORDER_STATUS_INITIALIZED,
            'payment_review'  => Config::ORDER_STATUS_INITIALIZED,
            'processing'      => Config::ORDER_STATUS_IN_PROGRESS,
            'complete'        => Config::ORDER_STATUS_DELIVERED,
            'closed'          => Config::ORDER_STATUS_DELIVERED,
            'canceled'        => Config::ORDER_STATUS_CANCELLED,
            'fraud'           => Config::ORDER_STATUS_CANCELLED,
        ]);

        $expectations = [
            'pending'         => Config::ORDER_STATUS_INITIALIZED,
            'pending_payment' => Config::ORDER_STATUS_INITIALIZED,
            'holded'          => Config::ORDER_STATUS_INITIALIZED,
            'payment_review'  => Config::ORDER_STATUS_INITIALIZED,
            'processing'      => Config::ORDER_STATUS_IN_PROGRESS,
            'complete'        => Config::ORDER_STATUS_DELIVERED,
            'closed'          => Config::ORDER_STATUS_DELIVERED,
            'canceled'        => Config::ORDER_STATUS_CANCELLED,
            'fraud'           => Config::ORDER_STATUS_CANCELLED,
        ];
        foreach ($expectations as $magentoStatus => $expected) {
            $this->assertSame($expected, $this->mapper->resolve($magentoStatus), "status: $magentoStatus");
        }
    }

    /**
     * @return void
     */
    public function testResolveRefusesAnUnmappedStatusInsteadOfFallingBack(): void
    {
        $this->config->method('getOrderStatusMapping')->willReturn([]);

        $this->expectException(\LogicException::class);

        $this->mapper->resolve('some_custom_status');
    }

    /**
     * @return void
     */
    public function testResolveUsesMerchantConfiguredMappingOverDefault(): void
    {
        $this->config->method('getOrderStatusMapping')->willReturn([
            'processing' => Config::ORDER_STATUS_DELIVERED,
        ]);

        $this->assertSame(Config::ORDER_STATUS_DELIVERED, $this->mapper->resolve('processing'));
    }
}
