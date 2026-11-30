<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Controller\Adminhtml;

use Yespo\Cdp\Test\Integration\NeutralUrlSettingsTrait;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\TestFramework\TestCase\AbstractBackendController;

/**
 * The admin setup actions over HTTP.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoAppArea adminhtml
 */
class SetupActionsTest extends AbstractBackendController
{
    use NeutralUrlSettingsTrait;

    /**
     * @var string
     */
    protected $resource = 'Yespo_Cdp::config_general';

    /**
     * @var string
     */
    protected $uri = 'backend/yespo/setup/dataSyncStatus';

    /**
     * @var string
     */
    protected $httpMethod = HttpRequest::METHOD_POST;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->neutralizeDevStoreUrls($this->_objectManager);
    }

    /**
     * @return void
     */
    public function testDataSyncStatusAnswersWithTheCurrentState(): void
    {
        $this->getRequest()->setMethod(HttpRequest::METHOD_POST);
        $this->dispatch($this->uri);

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $data = json_decode((string) $this->getResponse()->getBody(), true);
        $this->assertIsArray($data, (string) $this->getResponse()->getBody());
        $this->assertTrue($data['success']);
        $this->assertArrayHasKey('sectionState', $data);
        $this->assertArrayHasKey('contactsRowState', $data);
    }

    /**
     * @return void
     */
    public function testDataSyncStatusRejectsAGet(): void
    {
        $this->getRequest()->setMethod(HttpRequest::METHOD_GET);
        $this->dispatch($this->uri);

        $this->assertSame(404, $this->getResponse()->getHttpResponseCode());
    }
}
