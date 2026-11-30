<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Tracking\CustomerDataBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerDataBuilderTest extends TestCase
{
    private Config&MockObject $config;
    private CustomerDataBuilder $builder;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config  = $this->createMock(Config::class);
        $this->builder = new CustomerDataBuilder($this->config);
    }

    /**
     * @return void
     */
    public function testBuildIncludesEventNameSiteIdIdentityAndCookie(): void
    {
        $this->config->method('getSiteId')->with(1)->willReturn('4E75283');

        $data = ['externalCustomerId' => '5', 'user_email' => 'a@example.com'];
        $payload = $this->builder->build(1, $data, 'sc-cookie');

        $this->assertSame('CustomerData', $payload['GeneralInfo']['eventName']);
        $this->assertSame('4E75283', $payload['GeneralInfo']['siteId']);
        $this->assertSame('5', $payload['GeneralInfo']['externalCustomerId']);
        $this->assertSame('a@example.com', $payload['GeneralInfo']['user_email']);
        $this->assertSame(['sc' => 'sc-cookie'], $payload['GeneralInfo']['cookies']);
    }

    /**
     * @return void
     */
    public function testBuildOmitsCookiesWhenScCookieIsNull(): void
    {
        $payload = $this->builder->build(1, []);

        $this->assertArrayNotHasKey('cookies', $payload['GeneralInfo']);
    }
}
