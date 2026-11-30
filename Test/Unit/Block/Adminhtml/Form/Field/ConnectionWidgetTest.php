<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Block\Adminhtml\Form\Field\ConnectionWidget;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConnectionWidgetTest extends TestCase
{
    private Config&MockObject $config;
    private WebsiteResolver&MockObject $websiteResolver;
    private StoreManagerInterface&MockObject $storeManager;
    private DataSyncState&MockObject $dataSyncState;
    private AuthorizationInterface&MockObject $authorization;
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

        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnCallback(static fn (string $route): string => 'admin/' . $route);
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getUrlBuilder')->willReturn($urlBuilder);
        $this->authorization = $this->createMock(AuthorizationInterface::class);
        $context->method('getAuthorization')->willReturn($this->authorization);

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
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->assertTrue($this->block->isConnected());
    }

    public function testIsConnectedFalseWhenApiKeyEmpty(): void
    {
        $this->config->method('isConnectedRaw')->willReturn(false);
        $this->assertFalse($this->block->isConnected());
    }

    public function testIsInvalidKeyErrorDelegatesToConfig(): void
    {
        $this->config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_INVALID_KEY);
        $this->assertTrue($this->block->isInvalidKeyError());
    }

    public function testIsConnectionFailureErrorDelegatesToConfig(): void
    {
        $this->config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_CONNECTION_FAILURE);
        $this->assertTrue($this->block->isConnectionFailureError());
    }

    public function testIsWebPushRegisteredWhenDomainRegisteredAndScriptsInstalled(): void
    {
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->config->method('getWebPushPageScriptRaw')->willReturn('<script>es</script>');
        $this->config->method('getWebPushSwContentRaw')->willReturn('importScripts("sw.js");');

        $this->assertTrue($this->block->isWebPushRegistered());
    }

    public function testIsWebPushNotRegisteredWhenDomainIsInYespoButScriptsWereNeverInstalled(): void
    {
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->config->method('getWebPushPageScriptRaw')->willReturn('');
        $this->config->method('getWebPushSwContentRaw')->willReturn('');

        $this->assertFalse($this->block->isWebPushRegistered());
    }

    public function testIsWebPushNotRegisteredWhenServiceWorkerIsMissing(): void
    {
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->config->method('getWebPushPageScriptRaw')->willReturn('<script>es</script>');
        $this->config->method('getWebPushSwContentRaw')->willReturn('');

        $this->assertFalse($this->block->isWebPushRegistered());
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

        $this->websiteResolver->method('getDomain')->willReturn('shop.test');

        $this->assertSame(
            [
                ['value' => '1', 'label' => 'Main'],
                ['value' => '2', 'label' => 'Second'],
            ],
            $this->block->getWebsiteOptions()
        );
    }

    public function testGetWebsiteOptionsSkipsWebsiteWithoutStoreView(): void
    {
        $this->storeManager->method('getWebsites')->willReturn([
            1 => $this->makeWebsite(1, 'Main'),
            3 => $this->makeWebsite(3, 'Empty'),
        ]);
        $this->websiteResolver->method('getDomain')->willReturnCallback(
            static fn (int $websiteId): string => $websiteId === 1 ? 'shop.test' : ''
        );

        $this->assertSame([['value' => '1', 'label' => 'Main']], $this->block->getWebsiteOptions());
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
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(3);
        $this->assertSame(3, $this->block->getConnectedWebsiteId());
    }

    public function testGetConnectedWebsiteNameResolvesViaWebsiteResolver(): void
    {
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(3);
        $this->websiteResolver->method('getWebsiteName')->with(3)->willReturn('Main Website');

        $this->assertSame('Main Website', $this->block->getConnectedWebsiteName());
    }

    public function testGetConnectedWebsiteNameEmptyWhenNotConnected(): void
    {
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(null);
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

    /**
     * @return void
     */
    public function testEveryActionUrlPointsToAnExistingSetupController(): void
    {
        $urls = [
            $this->block->getSaveApiKeyUrl(),
            $this->block->getConnectDomainUrl(),
            $this->block->getConnectWebPushUrl(),
            $this->block->getDisconnectUrl(),
            $this->block->getEnableDataSyncUrl(),
            $this->block->getDisableDataSyncUrl(),
            $this->block->getDataSyncStatusUrl(),
            $this->block->getRetryDataSyncUrl(),
        ];

        foreach ($urls as $url) {
            $this->assertMatchesRegularExpression('#^admin/yespo/setup/[a-zA-Z]+$#', $url);
            $controller = 'Yespo\\Cdp\\Controller\\Adminhtml\\Setup\\' . ucfirst(substr($url, strlen('admin/yespo/setup/')));
            $this->assertTrue(class_exists($controller), $url . ' -> ' . $controller);
        }
        $this->assertCount(8, array_unique($urls));
    }

    /**
     * @return void
     */
    public function testDataSyncIconForEveryState(): void
    {
        $this->assertSame(
            ['class' => 'yespo-row__icon--success', 'symbol' => '&#10003;'],
            $this->block->getDataSyncIconRender(Config::DATA_SYNC_STATE_SUCCESS)
        );
        $this->assertSame(
            ['class' => 'yespo-row__icon--error', 'symbol' => '!'],
            $this->block->getDataSyncIconRender(Config::DATA_SYNC_STATE_ERROR)
        );
        $this->assertSame(
            ['class' => 'yespo-row__icon--loading', 'symbol' => ''],
            $this->block->getDataSyncIconRender(Config::DATA_SYNC_STATE_LOADING)
        );
        $this->assertSame(['class' => 'yespo-hidden', 'symbol' => ''], $this->block->getDataSyncIconRender(''));
    }

    /**
     * @return void
     */
    public function testSectionSuccessAndErrorOnlyShowWhileDataSyncIsEnabled(): void
    {
        $snapshots = [
            [true, Config::DATA_SYNC_STATE_SUCCESS, true, false],
            [true, Config::DATA_SYNC_STATE_ERROR, false, true],
            [false, Config::DATA_SYNC_STATE_ERROR, false, false],
            [false, Config::DATA_SYNC_STATE_SUCCESS, false, false],
        ];
        foreach ($snapshots as [$enabled, $state, $success, $error]) {
            $dataSyncState = $this->createMock(DataSyncState::class);
            $dataSyncState->method('getSnapshot')->willReturn([
                'dataSyncEnabled' => $enabled,
                'sectionState'    => $state,
                'ordersRowState'  => Config::DATA_SYNC_STATE_DEFAULT,
                'errorType'       => Config::CONTACTS_ERROR_TYPE_NONE,
                'ordersErrorType' => Config::CONTACTS_ERROR_TYPE_NONE,
            ]);
            $block = new ConnectionWidget(
                $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock(),
                $this->config,
                $this->websiteResolver,
                $this->storeManager,
                $dataSyncState
            );

            $this->assertSame($success, $block->isDataSyncSectionSuccess(), "$state enabled=" . var_export($enabled, true));
            $this->assertSame($error, $block->isDataSyncSectionError(), "$state enabled=" . var_export($enabled, true));
        }
    }

    /**
     * @return void
     */
    public function testSimpleStateGettersDelegateToConfig(): void
    {
        $this->config->method('getOrganisationNameRaw')->willReturn('Acme Store');
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('isDomainRegisteredRaw')->willReturn(true);

        $this->assertSame('Acme Store', $this->block->getOrganisationName());
        $this->assertTrue($this->block->isIntegrationEnabled());
        $this->assertTrue($this->block->isDomainRegistered());
    }

    /**
     * @return void
     */
    public function testCanDisconnectFollowsTheDisconnectAclResource(): void
    {
        $this->authorization->expects($this->exactly(2))->method('isAllowed')
            ->with('Yespo_Cdp::config_disconnect')
            ->willReturnOnConsecutiveCalls(true, false);

        $this->assertTrue($this->block->canDisconnect());
        $this->assertFalse($this->block->canDisconnect());
    }
}
