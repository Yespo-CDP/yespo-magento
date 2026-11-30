<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Plugin\MessageQueue;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\MessageQueue\DefaultValueProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yespo\Cdp\Plugin\MessageQueue\DefaultConnectionPlugin;

class DefaultConnectionPluginTest extends TestCase
{
    private DeploymentConfig&MockObject $deploymentConfig;
    private DefaultConnectionPlugin $plugin;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->deploymentConfig = $this->createMock(DeploymentConfig::class);
        $this->plugin = new DefaultConnectionPlugin($this->deploymentConfig);
    }

    /**
     * Provider without the DeploymentConfig argument, as in Magento 2.4.4.
     *
     * @return DefaultValueProvider
     */
    private function legacyProvider(): DefaultValueProvider
    {
        return new class extends DefaultValueProvider {
            public function __construct()
            {
            }
        };
    }

    /**
     * Provider with the DeploymentConfig argument, as in newer Magento.
     *
     * @return DefaultValueProvider
     */
    private function modernProvider(): DefaultValueProvider
    {
        return new class extends DefaultValueProvider {
            public function __construct(public string $kind = 'db', public string $name = 'magento', public ?object $config = null)
            {
            }
        };
    }

    /**
     * @return void
     */
    public function testLegacyCoreUsesTheEnvPhpDefaultConnection(): void
    {
        $this->deploymentConfig->method('get')->with('queue/default_connection')->willReturn('db');

        $this->assertSame('db', $this->plugin->afterGetConnection($this->legacyProvider(), 'amqp'));
    }

    /**
     * @return void
     */
    public function testLegacyCoreKeepsItsResultWhenNothingIsConfigured(): void
    {
        $this->deploymentConfig->method('get')->willReturn(null);

        $this->assertSame('amqp', $this->plugin->afterGetConnection($this->legacyProvider(), 'amqp'));
    }

    /**
     * @return void
     */
    public function testCoreThatReadsTheSettingItselfIsLeftAlone(): void
    {
        $this->deploymentConfig->expects($this->never())->method('get');

        $this->assertSame('stomp', $this->plugin->afterGetConnection($this->modernProvider(), 'stomp'));
    }
}
