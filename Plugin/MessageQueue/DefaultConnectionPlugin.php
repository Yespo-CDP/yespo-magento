<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Plugin\MessageQueue;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\MessageQueue\DefaultValueProvider;

/**
 * Makes queue/default_connection from env.php work on Magento versions whose core ignores it.
 */
class DefaultConnectionPlugin
{
    private const CONFIG_PATH = 'queue/default_connection';

    private ?bool $coreHandlesIt = null;

    /**
     * @param DeploymentConfig $deploymentConfig
     */
    public function __construct(private readonly DeploymentConfig $deploymentConfig)
    {
    }

    /**
     * @param DefaultValueProvider $subject
     * @param string $result
     * @return string
     * @throws \Magento\Framework\Exception\FileSystemException
     * @throws \Magento\Framework\Exception\RuntimeException
     */
    public function afterGetConnection(DefaultValueProvider $subject, $result): string
    {
        if ($this->coreHandlesIt($subject)) {
            return $result;
        }

        $configured = $this->deploymentConfig->get(self::CONFIG_PATH);
        return is_string($configured) && $configured !== '' ? $configured : $result;
    }

    /**
     * @param DefaultValueProvider $subject
     * @return bool
     */
    private function coreHandlesIt(DefaultValueProvider $subject): bool
    {
        if ($this->coreHandlesIt === null) {
            $constructor = (new \ReflectionClass($subject))->getConstructor();
            $this->coreHandlesIt = $constructor !== null && $constructor->getNumberOfParameters() > 2;
        }

        return $this->coreHandlesIt;
    }
}
