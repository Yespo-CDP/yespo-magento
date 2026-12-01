<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration;

use Magento\Framework\App\ResourceConnection;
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
     * Also in the database, for the *Raw() readers.
     *
     * @param string $path
     * @param string $value
     * @return void
     */
    protected function setStoredConfig(string $path, string $value): void
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $resource->getConnection()->insertOnDuplicate(
            $resource->getTableName('core_config_data'),
            ['scope' => 'default', 'scope_id' => 0, 'path' => $path, 'value' => $value],
            ['value']
        );
        $this->setConfig($path, $value);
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
