<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Controller\Frontend;

use Yespo\Cdp\Model\ServiceWorker\Writer as ServiceWorkerWriter;
use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;

/**
 * Routes the Web Push service worker.
 */
class Router implements RouterInterface
{
    /**
     * @param ActionFactory $actionFactory
     * @param ServiceWorkerWriter $serviceWorkerWriter
     */
    public function __construct(
        private readonly ActionFactory $actionFactory,
        private readonly ServiceWorkerWriter $serviceWorkerWriter
    ) {
    }

    /**
     * @param RequestInterface $request
     * @return ActionInterface|null
     */
    public function match(RequestInterface $request): ?ActionInterface
    {
        if (!$request instanceof HttpRequest) {
            return null;
        }

        $pathInfo = trim((string) $request->getPathInfo(), '/');

        $websiteId = $this->serviceWorkerWriter->matchWebsiteId($pathInfo);
        if ($websiteId !== null) {
            $request->setParams(['website_id' => $websiteId]);
            return $this->actionFactory->create(ServiceWorker::class);
        }

        return null;
    }
}
