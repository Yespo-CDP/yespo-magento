<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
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
 * Class Router
 * @package Yespo\Cdp\Controller\Frontend
 */
class Router implements RouterInterface
{
    private const MANIFEST_PATH = 'manifest.json';

    /**
     * Router constructor.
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

        if ($pathInfo === self::MANIFEST_PATH) {
            return $this->actionFactory->create(Manifest::class);
        }

        $websiteId = $this->serviceWorkerWriter->matchWebsiteId($pathInfo);
        if ($websiteId !== null) {
            $request->setParams(['website_id' => $websiteId]);
            return $this->actionFactory->create(ServiceWorker::class);
        }

        return null;
    }
}
