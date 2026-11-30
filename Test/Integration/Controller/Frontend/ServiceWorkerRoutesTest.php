<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Controller\Frontend;

use Yespo\Cdp\Test\Integration\AbstractYespoControllerTestCase;
use Laminas\Http\Header\HeaderInterface;

/**
 * The Web Push storefront URLs over HTTP.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoAppArea frontend
 */
class ServiceWorkerRoutesTest extends AbstractYespoControllerTestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->setStoredConfig('yespo_cdp/integration/enabled', '1');
        $this->setStoredConfig('yespo_cdp/integration/connected_website_id', '1');
        $this->setStoredConfig('yespo_cdp/integration/webpush_sw_content', "importScripts('https://push.test/sw.js');");
    }

    /**
     * @param string $name
     * @return string
     */
    private function header(string $name): string
    {
        $header = $this->response()->getHeader($name);
        $this->assertInstanceOf(HeaderInterface::class, $header, $name . ' header');
        return (string) $header->getFieldValue();
    }

    /**
     * @return void
     */
    public function testTheServiceWorkerOfTheConnectedWebsiteIsServed(): void
    {
        $this->dispatch('/push-yespo-sw-1.js');

        $this->assertSame(200, $this->response()->getHttpResponseCode());
        $this->assertSame("importScripts('https://push.test/sw.js');", $this->response()->getBody());
        $this->assertStringContainsString('no-store', $this->header('Cache-Control'));
    }

    /**
     * @return void
     */
    public function testTheServiceWorkerOfAnotherWebsiteIsNotFound(): void
    {
        $this->dispatch('/push-yespo-sw-2.js');

        $this->assertSame(404, $this->response()->getHttpResponseCode());
        $this->assertSame('', $this->response()->getBody());
    }

    /**
     * @return void
     */
    public function testNothingIsServedWithoutStoredContent(): void
    {
        $this->setStoredConfig('yespo_cdp/integration/webpush_sw_content', '');

        $this->dispatch('/push-yespo-sw-1.js');

        $this->assertSame(404, $this->response()->getHttpResponseCode());
        $this->assertSame('', $this->response()->getBody());
    }
}
