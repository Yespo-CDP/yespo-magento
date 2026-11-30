<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Source;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config as YespoConfig;
use Magento\Config\Model\Config\CommentInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Psr\Log\LoggerInterface;

/**
 * Yespo contact groups for selection.
 */
class Groups implements OptionSourceInterface, CommentInterface
{
    private const CACHE_KEY        = 'yespo_cdp_groups_options';
    private const XML_PATH_ENABLED = 'yespo_cdp/integration/enabled';

    /** @var array<int, array{value: string, label: string}>|null */
    private ?array $options = null;

    /**
     * @param ApiClientInterface $apiClient
     * @param CacheInterface $cache
     * @param SerializerInterface $serializer
     * @param ScopeConfigInterface $scopeConfig
     * @param LoggerInterface $logger
     * @param YespoConfig $yespoConfig
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly CacheInterface $cache,
        private readonly SerializerInterface $serializer,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger,
        private readonly YespoConfig $yespoConfig
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        if ($this->options !== null) {
            return $this->options;
        }

        $cached = $this->cache->load(self::CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            /** @var array<int, array{value: string, label: string}> $decoded */
            $decoded       = $this->serializer->unserialize($cached);
            $this->options = $decoded;
            return $this->options;
        }

        $this->options = $this->fetchOptions();
        if ($this->options !== []) {
            $this->cache->save(
                (string) $this->serializer->serialize($this->options),
                self::CACHE_KEY,
                [Config::CACHE_TAG],
                $this->yespoConfig->getOptionsCacheLifetime()
            );
        }

        return $this->options;
    }

    /**
     * @param string $elementValue
     * @return string
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function getCommentText($elementValue): string
    {
        return (string) __(
            'List loaded from Yespo (Contacts > Segments). Enable the integration and save credentials, '
            . 'then click Refresh Options above to load available groups.'
        );
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function fetchOptions(): array
    {
        if (!$this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED)) {
            return [];
        }

        try {
            $groups = $this->apiClient->getGroups();
        } catch (\Throwable $e) {
            $this->logger->warning('Yespo CDP: failed to load groups: ' . ThrowableFormatter::describe($e));
            return [];
        }

        $options = [];
        foreach ($groups as $group) {
            $name = isset($group['name']) ? (string) $group['name'] : '';
            if ($name === '') {
                continue;
            }
            $id        = isset($group['id']) ? (string) $group['id'] : '';
            $options[] = [
                'value' => $name,
                'label' => $id !== '' ? sprintf('%s (%s)', $name, $id) : $name,
            ];
        }

        return $options;
    }
}
