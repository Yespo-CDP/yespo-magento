<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration;

use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\TestFramework\TestCase\AbstractController;

/**
 * Base for tests that dispatch a full storefront request.
 */
abstract class AbstractYespoControllerTestCase extends AbstractController
{
    use NeutralUrlSettingsTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->neutralizeDevStoreUrls($this->_objectManager);
    }

    /**
     * @param string $path
     * @param string $value
     * @return void
     */
    protected function setConfig(string $path, string $value): void
    {
        $this->setScopedConfig($this->_objectManager, $path, $value);
    }

    /**
     * @return HttpResponse
     */
    protected function response(): HttpResponse
    {
        $response = $this->getResponse();
        $this->assertInstanceOf(HttpResponse::class, $response);
        return $response;
    }
}
