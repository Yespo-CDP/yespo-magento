<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config as YespoConfig;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Psr\Log\LoggerInterface;

/**
 * Yespo contact custom field definitions, fetched from the API and cached.
 */
class CustomFieldRegistry
{
    private const CACHE_KEY        = 'yespo_cdp_custom_fields_registry';
    private const XML_PATH_ENABLED = 'yespo_cdp/integration/enabled';

    /**
     * Pause before refetching after a failure
     */
    private const RETRY_AFTER_FAILURE_SECONDS = 60;

    /** @var array<int, array{id: int, name: string, type: string}>|null */
    private ?array $fields = null;

    private int $retryAfter = 0;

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
     * @return array<int, array{id: int, name: string, type: string}>
     */
    public function getFields(): array
    {
        if ($this->fields !== null) {
            return $this->fields;
        }

        $cached = $this->cache->load(self::CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            /** @var array<int, array{id: int, name: string, type: string}> $decoded */
            $decoded      = $this->serializer->unserialize($cached);
            $this->fields = $decoded;
            return $this->fields;
        }

        if ($this->retryAfter > time()) {
            return [];
        }

        $fetched = $this->fetchFields();
        if ($fetched === null) {
            $this->retryAfter = time() + self::RETRY_AFTER_FAILURE_SECONDS;
            return [];
        }

        $this->fields = $fetched;
        if ($this->fields !== []) {
            $this->cache->save(
                (string) $this->serializer->serialize($this->fields),
                self::CACHE_KEY,
                [Config::CACHE_TAG],
                $this->yespoConfig->getOptionsCacheLifetime()
            );
        }

        return $this->fields;
    }

    /**
     * @param int $fieldId
     * @return string|null
     */
    public function getType(int $fieldId): ?string
    {
        foreach ($this->getFields() as $field) {
            if ($field['id'] === $fieldId) {
                return $field['type'] !== '' ? $field['type'] : null;
            }
        }

        return null;
    }

    /**
     * @return array<int, array{id: int, name: string, type: string}>|null
     */
    private function fetchFields(): ?array
    {
        if (!$this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED)) {
            return [];
        }

        try {
            $fieldLists = $this->apiClient->getAdditionalFields();
        } catch (\Throwable $e) {
            $this->logger->warning('Yespo CDP: failed to load custom fields: ' . ThrowableFormatter::describe($e));
            return null;
        }

        $fields = [];
        foreach ($fieldLists as $list) {
            foreach ($this->extractFields($list) as $field) {
                $normalized = $this->normalizeField($field);
                if ($normalized !== null) {
                    $fields[$normalized['id']] ??= $normalized;
                }
            }
        }

        return array_values($fields);
    }

    /**
     * @param array<string, mixed> $field
     * @return array{id: int, name: string, type: string}|null
     */
    private function normalizeField(array $field): ?array
    {
        $id = isset($field['id']) ? (int) $field['id'] : 0;
        if ($id <= 0) {
            return null;
        }
        $description = is_array($field['description'] ?? null) ? $field['description'] : [];

        return [
            'id'   => $id,
            'name' => isset($field['name']) ? (string) $field['name'] : (string) $id,
            'type' => isset($description['type']) ? (string) $description['type'] : '',
        ];
    }

    /**
     * @param array<string, mixed> $list
     * @return list<array<string, mixed>>
     */
    private function extractFields(array $list): array
    {
        $additionalFields = $list['additionalFields'] ?? [];
        if (!is_array($additionalFields)) {
            return [];
        }
        if (isset($additionalFields['id']) || isset($additionalFields['name'])) {
            $additionalFields = [$additionalFields];
        }

        $fields = [];
        foreach ($additionalFields as $field) {
            if (is_array($field)) {
                $fields[] = $field;
            }
        }

        return $fields;
    }
}
