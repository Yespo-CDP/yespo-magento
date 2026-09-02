<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Frontend;

use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;

/**
 * Class ServiceWorker
 * @package Yespo\Cdp\Controller\Frontend
 */
class ServiceWorker implements HttpGetActionInterface
{
    /**
     * ServiceWorker constructor.
     * @param ResultFactory $resultFactory
     * @param Config $config
     * @param RequestInterface $request
     */
    public function __construct(
        private readonly ResultFactory $resultFactory,
        private readonly Config $config,
        private readonly RequestInterface $request
    ) {
    }

    /**
     * @return Raw
     */
    public function execute(): Raw
    {
        /** @var Raw $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
        $result->setHeader('Content-Type', 'application/javascript; charset=utf-8');
        $result->setHeader('Cache-Control', 'no-cache, no-store, must-revalidate');

        $requestedWebsiteId = (int) $this->request->getParam('website_id');
        $connectedWebsiteId = $this->config->getConnectedWebsiteId();

        if ($connectedWebsiteId === null || $requestedWebsiteId !== $connectedWebsiteId) {
            $result->setHttpResponseCode(404);
            $result->setContents('');
            return $result;
        }

        $content = $this->config->getWebPushSwContent();
        $result->setContents(
            $content !== ''
                ? $content
                : '/* push-yespo-sw.js not configured - complete Web Push setup in eSputnik admin */'
        );

        return $result;
    }
}
