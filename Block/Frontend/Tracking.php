<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Frontend;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Tracking\ProductPageDataBuilder;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Catalog\Block\Product\View as ProductView;
use Magento\Catalog\Model\Layer\Resolver as LayerResolver;
use Magento\Catalog\Model\Product;
use Magento\Cookie\Helper\Cookie as CookieHelper;
use Magento\Customer\Model\Context as CustomerContext;
use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\Serialize\Serializer\JsonHexTag;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Settings and page data for the web tracking templates.
 *
 * @api
 */
class Tracking extends Template
{
    /**
     * @param Context $context
     * @param Config $config
     * @param CookieHelper $cookieHelper
     * @param StoreManagerInterface $storeManager
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param SecureHtmlRenderer $secureRenderer
     * @param LayerResolver $layerResolver
     * @param ProductPageDataBuilder $productPageDataBuilder
     * @param JsonHexTag $jsonSerializer
     * @param HttpContext $httpContext
     * @param Logger $yespoLogger
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly CookieHelper $cookieHelper,
        private readonly StoreManagerInterface $storeManager,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly SecureHtmlRenderer $secureRenderer,
        private readonly LayerResolver $layerResolver,
        private readonly ProductPageDataBuilder $productPageDataBuilder,
        private readonly JsonHexTag $jsonSerializer,
        private readonly HttpContext $httpContext,
        private readonly Logger $yespoLogger,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return bool
     */
    public function isGuest(): bool
    {
        return !(bool) $this->httpContext->getValue(CustomerContext::CONTEXT_AUTH);
    }

    /**
     * @return bool
     */
    public function isWebTrackingEnabled(): bool
    {
        return $this->config->isEnabled() && $this->config->isWebTrackingEnabled();
    }

    /**
     * @return string
     */
    public function getSiteId(): string
    {
        return $this->config->getSiteId();
    }

    /**
     * @return bool
     */
    public function isStatusCartTrackingEnabled(): bool
    {
        return $this->config->isStatusCartTrackingEnabled();
    }

    /**
     * @return bool
     */
    public function isCustomerDataTrackingEnabled(): bool
    {
        return $this->config->isCustomerDataTrackingEnabled();
    }

    /**
     * @return array{syncPhone: bool}
     */
    public function getPhoneSettings(): array
    {
        return [
            'syncPhone' => $this->config->isSyncPhoneEnabled(),
        ];
    }

    /**
     * @return bool
     */
    public function isCategoryPageTrackingEnabled(): bool
    {
        return $this->config->isCategoryPageTrackingEnabled();
    }

    /**
     * @return bool
     */
    public function isSearchRequestTrackingEnabled(): bool
    {
        return $this->config->isSearchRequestTrackingEnabled();
    }

    /**
     * @return string
     */
    public function getSearchQuery(): string
    {
        $query = $this->getRequest()->getParam('q', '');
        return is_string($query) ? trim($query) : '';
    }

    /**
     * @return string
     */
    public function getCategoryName(): string
    {
        try {
            /** @var \Magento\Catalog\Model\Category|null $category */
            $category = $this->layerResolver->get()->getCurrentCategory();
            return $category !== null ? htmlspecialchars_decode((string) $category->getData('name')) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param string $event
     * @param array<string, mixed> $data
     * @return string
     */
    public function getTrackingInitJson(string $event, array $data = []): string
    {
        return (string) $this->jsonSerializer->serialize([
            '*' => [
                'Yespo_Cdp/js/tracking' => [
                    'event'  => $event,
                    'siteId' => $this->getSiteId(),
                    'data'   => (object) $data,
                    'guest'  => $this->isGuest(),
                ],
            ],
        ]);
    }

    /**
     * @return string
     */
    public function getCustomerDataInitJson(): string
    {
        return $this->buildCustomerDataInitJson('Yespo_Cdp/js/checkout/customer-data');
    }

    /**
     * @return string
     */
    public function getAccountFormInitJson(): string
    {
        return $this->buildCustomerDataInitJson('Yespo_Cdp/js/account/customer-data');
    }

    /**
     * @param string $component
     * @return string
     */
    private function buildCustomerDataInitJson(string $component): string
    {
        $phone = $this->getPhoneSettings();
        return (string) $this->jsonSerializer->serialize([
            '*' => [
                $component => [
                    'siteId'    => $this->getSiteId(),
                    'syncPhone' => (bool) $phone['syncPhone'],
                ],
            ],
        ]);
    }

    /**
     * @return string
     */
    public function getProductPageDataJson(): string
    {
        $data = $this->getProductPageData();
        return $data === null ? '' : (string) $this->jsonSerializer->serialize($data);
    }

    /**
     * @return string
     */
    public function getProductPageInitJson(): string
    {
        $data = $this->getProductPageData();
        return $data === null ? '' : $this->getTrackingInitJson('ProductPage', $data);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getProductPageData(): ?array
    {
        try {
            $productView = $this->getLayout()->getBlock('product.info');
            $product     = $productView instanceof ProductView ? $productView->getProduct() : null;
            if (!$product instanceof Product || !$product->getId()) {
                return null;
            }
            if ($product->getTypeId() === 'bundle') {
                return null;
            }
            return $this->productPageDataBuilder->build($product);
        } catch (\Throwable $e) {
            $this->yespoLogger->warning('Yespo CDP: ProductPage event not built: ' . ThrowableFormatter::describe($e));
            return null;
        }
    }

    /**
     * @return bool
     */
    public function isCookieRestrictionModeEnabled(): bool
    {
        return (bool) $this->cookieHelper->isCookieRestrictionModeEnabled();
    }

    /**
     * @return int
     */
    public function getWebsiteId(): int
    {
        try {
            return (int) $this->storeManager->getWebsite()->getId();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return bool
     */
    public function isDebugEnabled(): bool
    {
        return $this->config->isDebugEnabled();
    }

    /**
     * @return string
     */
    public function getSiteScript(): string
    {
        return $this->wrapScripts($this->config->getSiteScript());
    }

    /**
     * @return string
     */
    public function getWebPushPageScript(): string
    {
        return $this->wrapScripts($this->config->getWebPushPageScript());
    }

    /**
     * @param string $html
     * @return string
     */
    private function wrapScripts(string $html): string
    {
        if ($html === '') {
            return '';
        }
        if (!preg_match_all('#<script\b([^>]*)>(.*?)</script>#is', $html, $matches, PREG_SET_ORDER)) {
            $this->yespoLogger->warning('Yespo CDP: the stored Yespo script has no <script> tag, nothing is rendered.');
            return '';
        }

        $rendered = '';
        foreach ($matches as [, $attributes, $scriptBody]) {
            $rendered .= $this->secureRenderer->renderTag(
                'script',
                $this->parseAttributes($attributes) + ['type' => 'text/plain', 'data-yespo-vendor-script' => '1'],
                $scriptBody,
                false
            );
        }
        return $rendered;
    }

    /**
     * @param string $attributes
     * @return array<string, string>
     */
    private function parseAttributes(string $attributes): array
    {
        preg_match_all(
            '/([a-zA-Z_:][\w:.-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?/',
            $attributes,
            $matches,
            PREG_SET_ORDER
        );

        $parsed = [];
        foreach ($matches as $match) {
            $name = strtolower($match[1]);
            if ($name === 'type' || $name === 'nonce') {
                continue;
            }
            $value = '';
            foreach ([2, 3, 4] as $group) {
                if (($match[$group] ?? '') !== '') {
                    $value = $match[$group];
                    break;
                }
            }
            $parsed[$name] = html_entity_decode($value, ENT_QUOTES);
        }
        return $parsed;
    }

    /**
     * @return string
     */
    protected function _toHtml(): string
    {
        if (!$this->websiteScopeValidator->isCurrentStoreAllowed()) {
            return '';
        }
        return parent::_toHtml();
    }
}
