<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Frontend;

use PHPUnit\Framework\Attributes\DataProvider;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Block\Frontend\Tracking;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Tracking\ProductPageDataBuilder;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Catalog\Block\Product\View as ProductView;
use Magento\Catalog\Model\Layer\Resolver as LayerResolver;
use Magento\Catalog\Model\Product;
use Magento\Cookie\Helper\Cookie as CookieHelper;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\Serialize\Serializer\JsonHexTag;
use Magento\Framework\View\Element\Template\Context;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TrackingTest extends TestCase
{
    private Config&MockObject $config;
    private CookieHelper&MockObject $cookieHelper;
    private StoreManagerInterface&MockObject $storeManager;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private SecureHtmlRenderer&MockObject $secureRenderer;
    private LayerResolver&MockObject $layerResolver;
    private ProductPageDataBuilder&MockObject $productPageDataBuilder;
    private HttpContext&MockObject $httpContext;
    private Logger&MockObject $yespoLogger;
    private Tracking $block;

    protected function setUp(): void
    {
        $context              = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $this->config         = $this->createMock(Config::class);
        $this->cookieHelper   = $this->createMock(CookieHelper::class);
        $this->storeManager   = $this->createMock(StoreManagerInterface::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(true);
        $this->secureRenderer     = $this->createMock(SecureHtmlRenderer::class);
        $this->layerResolver      = $this->getMockBuilder(LayerResolver::class)->disableOriginalConstructor()->getMock();
        $this->productPageDataBuilder = $this->createMock(ProductPageDataBuilder::class);
        $this->httpContext = $this->createMock(HttpContext::class);
        $this->yespoLogger = $this->createMock(Logger::class);

        $this->block = $this->makeBlock($context);
    }

    public function testIsCookieRestrictionModeEnabledDelegatesToHelper(): void
    {
        $this->cookieHelper->method('isCookieRestrictionModeEnabled')->willReturn(true);
        $this->assertTrue($this->block->isCookieRestrictionModeEnabled());
    }

    public function testIsCookieRestrictionModeEnabledReturnsFalse(): void
    {
        $this->cookieHelper->method('isCookieRestrictionModeEnabled')->willReturn(false);
        $this->assertFalse($this->block->isCookieRestrictionModeEnabled());
    }

    public function testGetWebsiteIdReturnsCurrentWebsiteId(): void
    {
        $website = $this->getMockBuilder(Website::class)->disableOriginalConstructor()->getMock();
        $website->method('getId')->willReturn('3');
        $this->storeManager->method('getWebsite')->willReturn($website);

        $this->assertSame(3, $this->block->getWebsiteId());
    }

    public function testGetWebsiteIdReturnsZeroOnException(): void
    {
        $this->storeManager->method('getWebsite')->willThrowException(new \RuntimeException('no website'));
        $this->assertSame(0, $this->block->getWebsiteId());
    }

    public function testIsDebugEnabledDelegatesToConfig(): void
    {
        $this->config->method('isDebugEnabled')->willReturn(true);
        $this->assertTrue($this->block->isDebugEnabled());
    }

    public function testIsDebugEnabledReturnsFalseByDefault(): void
    {
        $this->config->method('isDebugEnabled')->willReturn(false);
        $this->assertFalse($this->block->isDebugEnabled());
    }

    private function callToHtml(Tracking $block): string
    {
        $method = new \ReflectionMethod($block, '_toHtml');
        return (string) $method->invoke($block);
    }

    public function testToHtmlRendersRegardlessOfEnabledFlag(): void
    {
        $this->config->expects($this->never())->method('isEnabled');

        $block = $this->getMockBuilder(Tracking::class)
            ->setConstructorArgs([
                $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock(),
                $this->config,
                $this->cookieHelper,
                $this->storeManager,
                $this->websiteScopeValidator,
                $this->secureRenderer,
                $this->layerResolver,
                $this->productPageDataBuilder,
                new JsonHexTag(),
                $this->createMock(HttpContext::class),
                $this->createMock(Logger::class),
            ])
            ->onlyMethods(['fetchView', 'getTemplateFile', 'getTemplate'])
            ->getMock();

        $block->method('getTemplate')->willReturn('Yespo_Cdp::tracking/init.phtml');
        $block->method('getTemplateFile')->willReturn('/path/to/init.phtml');
        $block->method('fetchView')->willReturn('<script>eS_init_sentinel</script>');

        $this->assertSame('<script>eS_init_sentinel</script>', $this->callToHtml($block));
    }

    public function testToHtmlReturnsEmptyWhenStoreNotAllowed(): void
    {
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(false);

        $block = $this->makeBlock($this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock());

        $this->assertSame('', $this->callToHtml($block));
    }

    public function testGetSiteScriptReturnsEmptyWhenConfigEmpty(): void
    {
        $this->config->method('getSiteScript')->willReturn('');
        $this->secureRenderer->expects($this->never())->method('renderTag');
        $this->assertSame('', $this->block->getSiteScript());
    }

    public function testGetSiteScriptRendersEachScriptTagAsInert(): void
    {
        $this->config->method('getSiteScript')->willReturn('<script>console.log(1);</script>');
        $this->secureRenderer->expects($this->once())
            ->method('renderTag')
            ->with('script', ['type' => 'text/plain', 'data-yespo-vendor-script' => '1'], 'console.log(1);', false)
            ->willReturn('<script type="text/plain" data-yespo-vendor-script="1">console.log(1);</script>');

        $this->assertSame(
            '<script type="text/plain" data-yespo-vendor-script="1">console.log(1);</script>',
            $this->block->getSiteScript()
        );
    }

    /**
     * @return void
     */
    public function testGetSiteScriptKeepsTheAttributesOfAScriptTag(): void
    {
        $this->config->method('getSiteScript')
            ->willReturn('<script async src="https://cdn.esputnik.com/x.js?a=1&amp;b=2" type="text/javascript" nonce="x"></script>');
        $this->secureRenderer->expects($this->once())
            ->method('renderTag')
            ->with(
                'script',
                [
                    'async'                    => '',
                    'src'                      => 'https://cdn.esputnik.com/x.js?a=1&b=2',
                    'type'                     => 'text/plain',
                    'data-yespo-vendor-script' => '1',
                ],
                '',
                false
            )
            ->willReturn('<script></script>');

        $this->block->getSiteScript();
    }

    /**
     * @return void
     */
    public function testGetSiteScriptLogsWhenTheStoredScriptHasNoScriptTag(): void
    {
        $this->config->method('getSiteScript')->willReturn('<div>not a script</div>');
        $this->secureRenderer->expects($this->never())->method('renderTag');
        $this->yespoLogger->expects($this->once())->method('warning');

        $this->assertSame('', $this->block->getSiteScript());
    }

    public function testGetWebPushPageScriptRendersMultipleScriptTags(): void
    {
        $this->config->method('getWebPushPageScript')
            ->willReturn('<script>loader();</script><script>es("pushOn");</script>');
        $this->secureRenderer->expects($this->exactly(2))
            ->method('renderTag')
            ->willReturnOnConsecutiveCalls('<script type="text/plain">loader();</script>', '<script type="text/plain">es("pushOn");</script>');

        $this->assertSame(
            '<script type="text/plain">loader();</script><script type="text/plain">es("pushOn");</script>',
            $this->block->getWebPushPageScript()
        );
    }

    public function testIsWebTrackingEnabledRequiresBothFlags(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->assertTrue($this->block->isWebTrackingEnabled());
    }

    public function testIsWebTrackingEnabledFalseWhenIntegrationDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->assertFalse($this->block->isWebTrackingEnabled());
    }

    public function testGetSiteIdDelegatesToConfig(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $this->assertSame('4E75283', $this->block->getSiteId());
    }

    public function testGetCategoryNameReturnsEmptyOnException(): void
    {
        $this->layerResolver->method('get')->willThrowException(new \RuntimeException('no layer'));
        $this->assertSame('', $this->block->getCategoryName());
    }

    public function testGetProductPageDataJsonEncodesBuilderOutputForCurrentProduct(): void
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(279);
        $this->productPageDataBuilder->method('build')->with($product)
            ->willReturn(['productKey' => '279', 'price' => '123.00', 'isInStock' => 1]);

        $this->assertSame(
            '{"productKey":"279","price":"123.00","isInStock":1}',
            $this->makeBlockWithProductView($product)->getProductPageDataJson()
        );
    }

    public function testGetProductPageDataJsonLogsWhenTheBuilderFails(): void
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(279);
        $this->productPageDataBuilder->method('build')
            ->willThrowException(new \RuntimeException('Undefined rate from "UAH-EUR".'));
        $this->yespoLogger->expects($this->once())->method('warning')
            ->with($this->stringContains('Undefined rate'));

        $this->assertSame('', $this->makeBlockWithProductView($product)->getProductPageDataJson());
    }

    public function testGetProductPageDataJsonReturnsEmptyWithoutProductBlock(): void
    {
        $this->productPageDataBuilder->expects($this->never())->method('build');

        $this->assertSame('', $this->makeBlockWithProductView(null)->getProductPageDataJson());
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function searchQueryProvider(): array
    {
        return [
            'plain query'        => ['red shoes', 'red shoes'],
            'surrounding spaces' => ['  red shoes  ', 'red shoes'],
            'no query'           => ['', ''],
            'array (q[]=x)'      => [['x'], ''],
        ];
    }

    /**
     * @param mixed $param
     * @param string $expected
     * @return void
     * @dataProvider searchQueryProvider
     */
    #[DataProvider('searchQueryProvider')]
    public function testGetSearchQueryReadsTheQParam(mixed $param, string $expected): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with('q', '')->willReturn($param);
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getRequest')->willReturn($request);

        $this->assertSame($expected, $this->makeBlock($context)->getSearchQuery());
    }

    /**
     * @param Context&MockObject $context
     * @return Tracking
     */
    private function makeBlock(Context $context): Tracking
    {
        return new Tracking(
            $context,
            $this->config,
            $this->cookieHelper,
            $this->storeManager,
            $this->websiteScopeValidator,
            $this->secureRenderer,
            $this->layerResolver,
            $this->productPageDataBuilder,
            new JsonHexTag(),
            $this->httpContext,
            $this->yespoLogger
        );
    }

    /**
     * @param (Product&MockObject)|null $product
     * @return Tracking
     */
    private function makeBlockWithProductView(?Product $product): Tracking
    {
        $productView = null;
        if ($product !== null) {
            $productView = $this->getMockBuilder(ProductView::class)->disableOriginalConstructor()->getMock();
            $productView->method('getProduct')->willReturn($product);
        }
        $layout = $this->createMock(LayoutInterface::class);
        $layout->method('getBlock')->with('product.info')->willReturn($productView ?? false);

        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getLayout')->willReturn($layout);

        return $this->makeBlock($context);
    }

    /**
     * @return void
     */
    public function testPerEventTrackingFlagsFollowTheConfig(): void
    {
        $this->config->method('isStatusCartTrackingEnabled')->willReturn(true);
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(false);
        $this->config->method('isCategoryPageTrackingEnabled')->willReturn(true);
        $this->config->method('isSearchRequestTrackingEnabled')->willReturn(false);

        $this->assertTrue($this->block->isStatusCartTrackingEnabled());
        $this->assertFalse($this->block->isCustomerDataTrackingEnabled());
        $this->assertTrue($this->block->isCategoryPageTrackingEnabled());
        $this->assertFalse($this->block->isSearchRequestTrackingEnabled());
    }

    /**
     * @return void
     */
    public function testPhoneSettingsCarryThePhoneSyncFlag(): void
    {
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);

        $this->assertSame(['syncPhone' => true], $this->block->getPhoneSettings());
    }

    public function testGetTrackingInitJsonWrapsEventSiteIdAndData(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');

        $json = $this->block->getTrackingInitJson('CategoryPage', ['categoryKey' => 'Shoes']);

        $this->assertSame(
            ['*' => ['Yespo_Cdp/js/tracking' => [
                'event'  => 'CategoryPage',
                'siteId' => '4E75283',
                'data'   => ['categoryKey' => 'Shoes'],
                'guest'  => true,
            ]]],
            json_decode($json, true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testGetTrackingInitJsonMarksLoggedInVisitorAsNotGuest(): void
    {
        $this->httpContext->method('getValue')->with('customer_logged_in')->willReturn(true);

        $decoded = json_decode(
            $this->block->getTrackingInitJson('CategoryPage', ['categoryKey' => 'Shoes']),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertFalse($decoded['*']['Yespo_Cdp/js/tracking']['guest']);
    }

    public function testGetTrackingInitJsonEncodesEmptyDataAsObject(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');

        $this->assertStringContainsString('"data":{}', $this->block->getTrackingInitJson('MainPage'));
    }

    public function testGetTrackingInitJsonHexEscapesMarkupInValues(): void
    {
        $this->config->method('getSiteId')->willReturn('site"</script><b>&');

        $json = $this->block->getTrackingInitJson('SearchRequest', ['query' => '</script><script>alert(1)</script>']);

        $this->assertStringNotContainsString('<', $json);
        $this->assertStringNotContainsString('>', $json);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('site"</script><b>&', $decoded['*']['Yespo_Cdp/js/tracking']['siteId']);
        $this->assertSame(
            '</script><script>alert(1)</script>',
            $decoded['*']['Yespo_Cdp/js/tracking']['data']['query']
        );
    }

    public function testGetProductPageInitJsonWrapsBuilderOutputAsProductPageEvent(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(279);
        $this->productPageDataBuilder->method('build')->with($product)
            ->willReturn(['productKey' => '279', 'price' => '123.00', 'isInStock' => 1]);

        $decoded = json_decode(
            $this->makeBlockWithProductView($product)->getProductPageInitJson(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertSame(
            ['event' => 'ProductPage', 'siteId' => '4E75283',
             'data'  => ['productKey' => '279', 'price' => '123.00', 'isInStock' => 1],
             'guest' => true],
            $decoded['*']['Yespo_Cdp/js/tracking']
        );
    }

    public function testGetProductPageInitJsonReturnsEmptyWithoutProduct(): void
    {
        $this->productPageDataBuilder->expects($this->never())->method('build');

        $this->assertSame('', $this->makeBlockWithProductView(null)->getProductPageInitJson());
    }

    public function testGetProductPageInitJsonReturnsEmptyWhenBuilderThrows(): void
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(279);
        $this->productPageDataBuilder->method('build')->willThrowException(new \RuntimeException('boom'));

        $this->assertSame('', $this->makeBlockWithProductView($product)->getProductPageInitJson());
    }

    public function testGetCustomerDataInitJsonCarriesSiteIdAndPhoneSettings(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);

        $decoded = json_decode($this->block->getCustomerDataInitJson(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(
            ['siteId' => '4E75283', 'syncPhone' => true],
            $decoded['*']['Yespo_Cdp/js/checkout/customer-data']
        );
    }

    public function testGetAccountFormInitJsonCarriesSiteIdAndPhoneSettings(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $this->config->method('isSyncPhoneEnabled')->willReturn(false);

        $decoded = json_decode($this->block->getAccountFormInitJson(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(
            ['siteId' => '4E75283', 'syncPhone' => false],
            $decoded['*']['Yespo_Cdp/js/account/customer-data']
        );
        $this->assertArrayNotHasKey('Yespo_Cdp/js/checkout/customer-data', $decoded['*']);
    }

    public function testProductPageIsNotReportedForABundle(): void
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(255);
        $product->method('getTypeId')->willReturn('bundle');
        $this->productPageDataBuilder->expects($this->never())->method('build');

        $block = $this->makeBlockWithProductView($product);

        $this->assertSame('', $block->getProductPageDataJson());
        $this->assertSame('', $block->getProductPageInitJson());
    }
}
