<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Source;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Config as YespoConfig;
use Yespo\Cdp\Model\Config\Source\Groups;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GroupsTest extends TestCase
{
    private ApiClientInterface&MockObject $apiClient;
    private CacheInterface&MockObject $cache;
    private SerializerInterface&MockObject $serializer;
    private ScopeConfigInterface&MockObject $scopeConfig;
    private LoggerInterface&MockObject $logger;
    private YespoConfig&MockObject $yespoConfig;
    private Groups $source;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->apiClient   = $this->createMock(ApiClientInterface::class);
        $this->cache       = $this->createMock(CacheInterface::class);
        $this->serializer  = $this->createMock(SerializerInterface::class);
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->logger      = $this->createMock(LoggerInterface::class);
        $this->yespoConfig = $this->createMock(YespoConfig::class);

        $this->source = new Groups(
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
    public function testToOptionArrayCacheHitSkipsApiCall(): void
    {
        $cachedOptions = [['value' => 'VIP', 'label' => 'VIP (7)']];
        $this->cache->method('load')->with('yespo_cdp_groups_options')->willReturn('serialized');
        $this->serializer->method('unserialize')->with('serialized')->willReturn($cachedOptions);
        $this->apiClient->expects($this->never())->method('getGroups');

        $this->assertSame($cachedOptions, $this->source->toOptionArray());
    }

    /**
     * @return void
     */
    public function testToOptionArrayHasNoLeadingDefaultOption(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getGroups')->willReturn([['id' => 1, 'name' => 'VIP']]);
        $this->serializer->method('serialize')->willReturn('serialized-groups');
        $this->yespoConfig->method('getOptionsCacheLifetime')->willReturn(3600);

        $options = $this->source->toOptionArray();

        $this->assertSame([['value' => 'VIP', 'label' => 'VIP (1)']], $options);
    }

    /**
     * @return void
     */
    public function testToOptionArrayValueIsGroupNameNotId(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getGroups')->willReturn([['id' => 42, 'name' => 'Newsletter']]);
        $this->serializer->method('serialize')->willReturn('serialized-groups');
        $this->yespoConfig->method('getOptionsCacheLifetime')->willReturn(3600);

        $options = $this->source->toOptionArray();

        $this->assertSame('Newsletter', $options[0]['value']);
        $this->assertSame('Newsletter (42)', $options[0]['label']);
    }

    /**
     * @return void
     */
    public function testToOptionArrayLabelIsBareNameWhenIdAbsent(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getGroups')->willReturn([['name' => 'No Id Group']]);
        $this->serializer->method('serialize')->willReturn('serialized-groups');
        $this->yespoConfig->method('getOptionsCacheLifetime')->willReturn(3600);

        $options = $this->source->toOptionArray();

        $this->assertSame(
            [['value' => 'No Id Group', 'label' => 'No Id Group']],
            $options
        );
    }

    /**
     * @return void
     */
    public function testToOptionArraySkipsGroupWithEmptyName(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getGroups')->willReturn([
            ['id' => 1, 'name' => ''],
            ['id' => 2, 'name' => 'Valid'],
        ]);
        $this->serializer->method('serialize')->willReturn('serialized-groups');
        $this->yespoConfig->method('getOptionsCacheLifetime')->willReturn(3600);

        $options = $this->source->toOptionArray();

        $this->assertSame([['value' => 'Valid', 'label' => 'Valid (2)']], $options);
    }

    /**
     * @return void
     */
    public function testToOptionArrayDoesNotCacheEmptyFetchResult(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getGroups')->willReturn([]);
        $this->cache->expects($this->never())->method('save');

        $this->assertSame([], $this->source->toOptionArray());
    }

    /**
     * @return void
     */
    public function testToOptionArrayReturnsEmptyArrayWhenIntegrationDisabled(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->apiClient->expects($this->never())->method('getGroups');

        $this->assertSame([], $this->source->toOptionArray());
    }

    /**
     * @return void
     */
    public function testGetCommentTextReturnsExpectedStaticString(): void
    {
        $this->assertSame(
            'List loaded from Yespo (Contacts > Segments). Enable the integration and save credentials, '
            . 'then click Refresh Options above to load available groups.',
            $this->source->getCommentText('')
        );
    }

    /**
     * @return void
     */
    public function testApiFailureGivesNoOptionsWithoutCachingThem(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->apiClient->method('getGroups')->willThrowException(new ApiException('HTTP 503', true, 503));

        $this->cache->expects($this->never())->method('save');
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('HTTP 503'));

        $this->assertSame([], $this->source->toOptionArray());
    }
}
