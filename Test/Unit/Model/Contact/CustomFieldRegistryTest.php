<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Config as YespoConfig;
use Yespo\Cdp\Model\Contact\CustomFieldRegistry;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CustomFieldRegistryTest extends TestCase
{
    private ApiClientInterface&MockObject $apiClient;
    private CacheInterface&MockObject $cache;
    private SerializerInterface&MockObject $serializer;
    private ScopeConfigInterface&MockObject $scopeConfig;
    private LoggerInterface&MockObject $logger;
    private YespoConfig&MockObject $yespoConfig;
    private CustomFieldRegistry $registry;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->apiClient  = $this->createMock(ApiClientInterface::class);
        $this->cache      = $this->createMock(CacheInterface::class);
        $this->serializer = $this->createMock(SerializerInterface::class);
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->logger      = $this->createMock(LoggerInterface::class);
        $this->yespoConfig = $this->createMock(YespoConfig::class);

        $this->registry = new CustomFieldRegistry(
            $this->apiClient,
            $this->cache,
            $this->serializer,
            $this->scopeConfig,
            $this->logger,
            $this->yespoConfig
        );
    }

    /**
     * @return void
     */
    public function testGetFieldsReturnsCachedValueWithoutCallingApi(): void
    {
        $cachedFields = [['id' => 10, 'name' => 'Custom10', 'type' => 'textfield']];
        $this->cache->method('load')->with('yespo_cdp_custom_fields_registry')->willReturn('serialized');
        $this->serializer->method('unserialize')->with('serialized')->willReturn($cachedFields);
        $this->apiClient->expects($this->never())->method('getAdditionalFields');

        $this->assertSame($cachedFields, $this->registry->getFields());
    }

    /**
     * @return void
     */
    public function testGetFieldsFetchesFromApiAndCachesResultOnCacheMiss(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->with('yespo_cdp/integration/enabled')->willReturn(true);
        $this->apiClient->method('getAdditionalFields')->willReturn([
            [
                'name'             => 'List A',
                'additionalFields' => [
                    ['id' => 10, 'name' => 'Custom10', 'description' => ['type' => 'textfield']],
                ],
            ],
        ]);
        $this->serializer->method('serialize')->willReturn('serialized-fields');
        $this->yespoConfig->method('getOptionsCacheLifetime')->willReturn(3600);

        $this->cache->expects($this->once())->method('save')->with(
            'serialized-fields',
            'yespo_cdp_custom_fields_registry',
            [\Magento\Framework\App\Config::CACHE_TAG],
            3600
        );

        $result = $this->registry->getFields();

        $this->assertSame([['id' => 10, 'name' => 'Custom10', 'type' => 'textfield']], $result);
    }

    /**
     * @return void
     */
    public function testGetFieldsReturnsEmptyArrayWhenIntegrationDisabled(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->apiClient->expects($this->never())->method('getAdditionalFields');
        $this->cache->expects($this->never())->method('save');

        $this->assertSame([], $this->registry->getFields());
    }

    /**
     * @return void
     */
    public function testGetFieldsReturnsEmptyArrayAndLogsWarningWhenApiThrows(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getAdditionalFields')->willThrowException(new \RuntimeException('API down'));
        $this->logger->expects($this->once())->method('warning')
            ->with($this->logicalAnd(
                $this->stringContains('Yespo CDP: failed to load custom fields:'),
                $this->stringContains('API down')
            ));
        $this->cache->expects($this->never())->method('save');

        $this->assertSame([], $this->registry->getFields());
    }

    /**
     * @return void
     */
    public function testGetFieldsDoesNotCacheEmptyFetchResult(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getAdditionalFields')->willReturn([]);
        $this->cache->expects($this->never())->method('save');

        $this->assertSame([], $this->registry->getFields());
    }

    /**
     * @return void
     */
    public function testGetTypeReturnsMatchingFieldType(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getAdditionalFields')->willReturn([
            [
                'additionalFields' => [
                    ['id' => 10, 'name' => 'Custom10', 'description' => ['type' => 'date']],
                ],
            ],
        ]);

        $this->assertSame('date', $this->registry->getType(10));
    }

    /**
     * @return void
     */
    public function testGetTypeReturnsNullWhenFieldNotFound(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getAdditionalFields')->willReturn([]);

        $this->assertNull($this->registry->getType(999));
    }

    /**
     * @return void
     */
    public function testGetTypeReturnsNullWhenFieldTypeIsEmptyString(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getAdditionalFields')->willReturn([
            [
                'additionalFields' => [
                    ['id' => 10, 'name' => 'Custom10'],
                ],
            ],
        ]);

        $this->assertNull($this->registry->getType(10));
    }

    /**
     * @return void
     */
    public function testFetchFieldsNormalizesSingleAdditionalFieldNotWrappedInArray(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getAdditionalFields')->willReturn([
            [
                'name' => 'List A',
                'additionalFields' => ['id' => 20, 'name' => 'Custom20', 'description' => ['type' => 'number']],
            ],
        ]);

        $result = $this->registry->getFields();

        $this->assertSame([['id' => 20, 'name' => 'Custom20', 'type' => 'number']], $result);
    }

    /**
     * @return void
     */
    public function testFetchFieldsDedupesFieldIdsAcrossMultipleLists(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getAdditionalFields')->willReturn([
            [
                'name' => 'List A',
                'additionalFields' => [
                    ['id' => 10, 'name' => 'Custom10 (list A)', 'description' => ['type' => 'textfield']],
                ],
            ],
            [
                'name' => 'List B',
                'additionalFields' => [
                    ['id' => 10, 'name' => 'Custom10 (list B)', 'description' => ['type' => 'textfield']],
                ],
            ],
        ]);

        $result = $this->registry->getFields();

        $this->assertCount(1, $result);
        $this->assertSame('Custom10 (list A)', $result[0]['name']);
    }

    /**
     * @return void
     */
    public function testAFailedFetchIsNotKeptForTheLifetimeOfTheProcess(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $calls = 0;
        $this->apiClient->method('getAdditionalFields')->willReturnCallback(function () use (&$calls): array {
            if (++$calls === 1) {
                throw new ApiException('HTTP 503', true, 503);
            }
            return [['additionalFields' => [['id' => 7, 'name' => 'Birthday', 'description' => ['type' => 'date']]]]];
        });

        $this->assertSame([], $this->registry->getFields());
        $this->assertSame([], $this->registry->getFields(), 'within the pause: no new API call');
        $this->assertSame(1, $calls);

        (new \ReflectionProperty(CustomFieldRegistry::class, 'retryAfter'))->setValue($this->registry, time() - 1);

        $this->assertSame('date', $this->registry->getType(7));
        $this->assertSame(2, $calls);
    }

    /**
     * @return void
     */
    public function testAnEmptyFieldListIsKeptWithoutRefetching(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->expects($this->once())->method('getAdditionalFields')->willReturn([]);

        $this->assertSame([], $this->registry->getFields());
        $this->assertNull($this->registry->getType(7));
        $this->assertSame([], $this->registry->getFields());
    }
}
