<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Frontend;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Cookie\Helper\Cookie as CookieHelper;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Class Tracking
 * @package Yespo\Cdp\Block\Frontend
 */
class Tracking extends Template
{
    /**
     * Tracking constructor.
     * @param Context $context
     * @param Config $config
     * @param CookieHelper $cookieHelper
     * @param StoreManagerInterface $storeManager
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param SecureHtmlRenderer $secureRenderer
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly CookieHelper $cookieHelper,
        private readonly StoreManagerInterface $storeManager,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly SecureHtmlRenderer $secureRenderer,
        array $data = []
    ) {
        parent::__construct($context, $data);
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
        if ($html === '' || preg_match_all('#<script>(.*?)</script>#s', $html, $matches) === false) {
            return '';
        }

        $rendered = '';
        foreach ($matches[1] as $scriptBody) {
            $rendered .= $this->secureRenderer->renderTag(
                'script',
                ['type' => 'text/plain', 'data-yespo-vendor-script' => '1'],
                $scriptBody,
                false
            );
        }
        return $rendered;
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
