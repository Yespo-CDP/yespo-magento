<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Frontend;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Pwa\ManifestBuilder;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;

/**
 * Class Manifest
 * @package Yespo\Cdp\Controller\Frontend
 */
class Manifest implements HttpGetActionInterface
{
    /**
     * Manifest constructor.
     * @param ResultFactory $resultFactory
     * @param Config $config
     * @param ManifestBuilder $manifestBuilder
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     */
    public function __construct(
        private readonly ResultFactory $resultFactory,
        private readonly Config $config,
        private readonly ManifestBuilder $manifestBuilder,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator
    ) {
    }

    /**
     * @return Raw
     */
    public function execute(): Raw
    {
        /** @var Raw $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
        $result->setHeader('Content-Type', 'application/manifest+json; charset=utf-8');

        if (!$this->config->isPwaManifestEnabled()
            || !$this->websiteScopeValidator->isCurrentStoreAllowed()
        ) {
            $result->setHttpResponseCode(404);
            $result->setContents('');
            return $result;
        }

        try {
            $manifest = $this->manifestBuilder->build();
        } catch (\Throwable $e) {
            $this->logger->error('[Yespo] Failed to build PWA manifest: ' . ThrowableFormatter::describe($e));
            $result->setHttpResponseCode(500);
            $result->setContents('');
            return $result;
        }

        $result->setContents((string) json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $result;
    }
}
