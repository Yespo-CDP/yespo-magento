<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Block\Adminhtml\Form\Field\ConnectionWidget;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConnectionWidgetTest extends TestCase
{
    private Config&MockObject $config;
    private WebsiteResolver&MockObject $websiteResolver;
    private StoreManagerInterface&MockObject $storeManager;
    private DataSyncState&MockObject $dataSyncState;
    private ConnectionWidget $block;

    protected function setUp(): void
    {
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnCallback(
            function (string $type) {
                /** @var class-string<object> $type */
                return $this->createMock($type);
            }
        );
        ObjectManager::setInstance($objectManager);

        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();

        $this->config          = $this->createMock(Config::class);
        $this->websiteResolver = $this->createMock(WebsiteResolver::class);
        $this->storeManager    = $this->createMock(StoreManagerInterface::class);
        $this->dataSyncState   = $this->createMock(DataSyncState::class);

        $this->block = new ConnectionWidget(
            $context,
            $this->config,
            $this->websiteResolver,
            $this->storeManager,
            $this->dataSyncState
        );
    }

    private function makeWebsite(int $id, string $name): WebsiteInterface&MockObject
    {
        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getId')->willReturn($id);
        $website->method('getName')->willReturn($name);
        return $website;
    }

    public function testIsConnectedTrueWhenApiKeyPresent(): void
    {
        $this->config->method('getApiKey')->willReturn('secret');
        $this->assertTrue($this->block->isConnected());
    }

    public function testIsConnectedFalseWhenApiKeyEmpty(): void
    {
        $this->config->method('getApiKey')->willReturn('');
        $this->assertFalse($this->block->isConnected());
    }

    public function testIsInvalidKeyErrorDelegatesToConfig(): void
    {
        $this->config->method('getDisabledReason')->willReturn(Config::DISABLED_REASON_INVALID_KEY);
        $this->assertTrue($this->block->isInvalidKeyError());
    }

    public function testIsConnectionFailureErrorDelegatesToConfig(): void
    {
        $this->config->method('getDisabledReason')->willReturn(Config::DISABLED_REASON_CONNECTION_FAILURE);
        $this->assertTrue($this->block->isConnectionFailureError());
    }

    public function testIsWebsiteSelectRequiredFalseForSingleWebsite(): void
    {
        $this->storeManager->method('getWebsites')->willReturn([1 => $this->makeWebsite(1, 'Main')]);
        $this->assertFalse($this->block->isWebsiteSelectRequired());
    }

    public function testIsWebsiteSelectRequiredTrueForMultipleWebsites(): void
    {
        $this->storeManager->method('getWebsites')->willReturn([
            1 => $this->makeWebsite(1, 'Main'),
            2 => $this->makeWebsite(2, 'Second'),
        ]);
        $this->assertTrue($this->block->isWebsiteSelectRequired());
    }

    public function testIsWebsiteSelectRequiredFalseOnStoreManagerFailure(): void
    {
        $this->storeManager->method('getWebsites')->willThrowException(new \RuntimeException('boom'));
        $this->assertFalse($this->block->isWebsiteSelectRequired());
    }

    public function testGetWebsiteOptionsMapsIdAndName(): void
    {
        $this->storeManager->method('getWebsites')->willReturn([
            1 => $this->makeWebsite(1, 'Main'),
            2 => $this->makeWebsite(2, 'Second'),
        ]);

        $this->assertSame(
            [
                ['value' => '1', 'label' => 'Main'],
                ['value' => '2', 'label' => 'Second'],
            ],
            $this->block->getWebsiteOptions()
        );
    }

    public function testGetWebsiteOptionsEmptyOnStoreManagerFailure(): void
    {
        $this->storeManager->method('getWebsites')->willThrowException(new \RuntimeException('boom'));
        $this->assertSame([], $this->block->getWebsiteOptions());
    }

    public function testGetSoleWebsiteIdReturnsIdWhenExactlyOne(): void
    {
        $this->storeManager->method('getWebsites')->willReturn([7 => $this->makeWebsite(7, 'Only')]);
        $this->assertSame(7, $this->block->getSoleWebsiteId());
    }

    public function testGetSoleWebsiteIdNullWhenMultiple(): void
    {
        $this->storeManager->method('getWebsites')->willReturn([
            1 => $this->makeWebsite(1, 'Main'),
            2 => $this->makeWebsite(2, 'Second'),
        ]);
        $this->assertNull($this->block->getSoleWebsiteId());
    }

    public function testGetSoleWebsiteIdNullWhenNone(): void
    {
        $this->storeManager->method('getWebsites')->willReturn([]);
        $this->assertNull($this->block->getSoleWebsiteId());
    }

    public function testGetConnectedWebsiteIdDelegatesToConfig(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(3);
        $this->assertSame(3, $this->block->getConnectedWebsiteId());
    }

    public function testGetConnectedWebsiteNameResolvesViaWebsiteResolver(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(3);
        $this->websiteResolver->method('getWebsiteName')->with(3)->willReturn('Main Website');

        $this->assertSame('Main Website', $this->block->getConnectedWebsiteName());
    }

    public function testGetConnectedWebsiteNameEmptyWhenNotConnected(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(null);
        $this->websiteResolver->expects($this->never())->method('getWebsiteName');

        $this->assertSame('', $this->block->getConnectedWebsiteName());
    }

    public function testGetDataSyncSnapshotDelegatesToDataSyncState(): void
    {
        $snapshot = ['dataSyncEnabled' => true, 'sectionState' => 'success'];
        $this->dataSyncState->method('getSnapshot')->willReturn($snapshot);

        $this->assertSame($snapshot, $this->block->getDataSyncSnapshot());
    }

    /**
     * @param array<string, mixed> $overrides
     * @return void
     */
    private function stubSnapshot(array $overrides = []): void
    {
        $this->dataSyncState->method('getSnapshot')->willReturn(array_merge([
            'dataSyncEnabled' => true,
            'sectionState'    => Config::DATA_SYNC_STATE_ERROR,
            'contactsRowState' => Config::DATA_SYNC_STATE_ERROR,
            'ordersRowState'  => Config::DATA_SYNC_STATE_DEFAULT,
            'errorType'       => Config::CONTACTS_ERROR_TYPE_NONE,
            'ordersErrorType' => Config::CONTACTS_ERROR_TYPE_NONE,
        ], $overrides));
    }

    public function testGetDataSyncErrorTextReturnsInvalidKeyMessageWhenEitherRowHasThatError(): void
    {
        $this->stubSnapshot(['ordersErrorType' => Config::CONTACTS_ERROR_TYPE_INVALID_KEY]);

        $this->assertStringContainsString('Invalid API key', $this->block->getDataSyncErrorText());
        $this->assertTrue($this->block->isDataSyncInvalidKeyError());
    }

    public function testGetDataSyncErrorTextReturnsOrdersOnlyMessageWhenTheOrdersRowIsInError(): void
    {
        $this->stubSnapshot([
            'contactsRowState' => Config::DATA_SYNC_STATE_SUCCESS,
            'ordersRowState'   => Config::DATA_SYNC_STATE_ERROR,
        ]);

        $this->assertTrue($this->block->isOrdersRowError());
        $this->assertSame(
            'Unable to load orders. Try again. If the problem persists, contact support.',
            $this->block->getDataSyncErrorText()
        );
    }

    public function testGetDataSyncErrorTextFallsBackToTheCombinedMessage(): void
    {
        $this->stubSnapshot();

        $this->assertFalse($this->block->isDataSyncInvalidKeyError());
        $this->assertFalse($this->block->isOrdersRowError());
        $this->assertSame(
            'Unable to load contacts and orders. Try again. If the problem persists, contact support.',
            $this->block->getDataSyncErrorText()
        );
    }
}
