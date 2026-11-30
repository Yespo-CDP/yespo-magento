<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

use Yespo\Cdp\Logger\Logger;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Loads the product data of order lines.
 */
class OrderProductDataResolver
{
    public const FALLBACK_CATEGORY = 'Uncategorized';

    private const CACHE_CAP = 5000;

    /**
     * @var array<int, array<int, string>>
     */
    private array $categoryByProduct = [];

    /**
     * @var array<int, array<int, array{url?: string, imageUrl?: string}>>
     */
    private array $mediaByProduct = [];

    /**
     * @var array<int, array<int, string>>
     */
    private array $descriptionByProduct = [];

    /**
     * @var array<int, array<int, true>>
     */
    private array $primedProducts = [];

    private int $primedCount = 0;

    private int $storeId = 0;

    /**
     * @param ProductCollectionFactory $productCollectionFactory
     * @param CategoryCollectionFactory $categoryCollectionFactory
     * @param ResourceConnection $resourceConnection
     * @param StoreManagerInterface $storeManager
     * @param Logger $logger
     */
    public function __construct(
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly CategoryCollectionFactory $categoryCollectionFactory,
        private readonly ResourceConnection $resourceConnection,
        private readonly StoreManagerInterface $storeManager,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param int[] $productIds
     * @param int $storeId
     * @return void
     */
    public function prime(array $productIds, int $storeId): void
    {
        $this->storeId = $storeId;

        $ids = array_values(array_unique(array_filter(
            array_map('intval', $productIds),
            static fn (int $id): bool => $id > 0
        )));
        $ids = array_values(array_diff($ids, array_keys($this->primedProducts[$storeId] ?? [])));
        if ($ids === []) {
            return;
        }

        if ($this->primedCount > self::CACHE_CAP) {
            $this->categoryByProduct    = [];
            $this->mediaByProduct       = [];
            $this->descriptionByProduct = [];
            $this->primedProducts       = [];
            $this->primedCount          = 0;
        }

        foreach ($ids as $id) {
            $this->primedProducts[$storeId][$id] = true;
        }
        $this->primedCount += count($ids);

        try {
            $this->primeCategories($ids, $storeId);
        } catch (\Throwable $e) {
            $this->logger->error('OrderProductDataResolver: category prime failed: ' . $e->getMessage());
        }

        try {
            $this->primeMedia($ids, $storeId);
        } catch (\Throwable $e) {
            $this->logger->error('OrderProductDataResolver: media prime failed: ' . $e->getMessage());
        }
    }

    /**
     * @return void
     */
    public function reset(): void
    {
        $this->categoryByProduct    = [];
        $this->mediaByProduct       = [];
        $this->descriptionByProduct = [];
        $this->primedProducts       = [];
        $this->primedCount          = 0;
    }

    /**
     * @param int $productId
     * @param int|null $fallbackProductId
     * @return string
     */
    public function category(int $productId, ?int $fallbackProductId = null): string
    {
        $categories = $this->categoryByProduct[$this->storeId] ?? [];
        if (($categories[$productId] ?? '') !== '') {
            return $categories[$productId];
        }
        if ($fallbackProductId !== null && ($categories[$fallbackProductId] ?? '') !== '') {
            return $categories[$fallbackProductId];
        }
        return self::FALLBACK_CATEGORY;
    }

    /**
     * @param int $productId
     * @return string|null
     */
    public function url(int $productId): ?string
    {
        return $this->mediaByProduct[$this->storeId][$productId]['url'] ?? null;
    }

    /**
     * @param int $productId
     * @return string|null
     */
    public function imageUrl(int $productId): ?string
    {
        return $this->mediaByProduct[$this->storeId][$productId]['imageUrl'] ?? null;
    }

    /**
     * @param int $productId
     * @return string|null
     */
    public function shortDescription(int $productId): ?string
    {
        $description = $this->descriptionByProduct[$this->storeId][$productId] ?? '';
        return $description !== '' ? $description : null;
    }

    /**
     * @param int[] $productIds
     * @param int $storeId
     * @return void
     * @throws LocalizedException
     */
    private function primeCategories(array $productIds, int $storeId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('catalog_category_product'),
                ['product_id', 'category_id']
            )
            ->where('product_id IN (?)', $productIds);

        /** @var list<array{product_id: string, category_id: string}> $rows */
        $rows = $connection->fetchAll($select);
        if ($rows === []) {
            return;
        }

        $categoryIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) $row['category_id'],
            $rows
        )));

        $collection = $this->categoryCollectionFactory->create();
        $collection->setStoreId($storeId);
        $collection->addAttributeToSelect('name');
        $collection->addFieldToFilter('entity_id', ['in' => $categoryIds]);

        /** @var array<int, array{name: string, level: int}> $categoryInfo */
        $categoryInfo = [];
        foreach ($collection as $category) {
            /** @var \Magento\Catalog\Model\Category $category */
            $categoryInfo[(int) $category->getId()] = [
                'name'  => trim((string) $category->getName()),
                'level' => (int) $category->getLevel(),
            ];
        }

        /** @var array<int, array{level: int, name: string}> $deepest */
        $deepest = [];
        foreach ($rows as $row) {
            $productId  = (int) $row['product_id'];
            $categoryId = (int) $row['category_id'];
            $info       = $categoryInfo[$categoryId] ?? null;
            if ($info === null || $info['name'] === '') {
                continue;
            }
            if (!isset($deepest[$productId]) || $info['level'] > $deepest[$productId]['level']) {
                $deepest[$productId] = ['level' => $info['level'], 'name' => $info['name']];
            }
        }

        foreach ($deepest as $productId => $info) {
            $this->categoryByProduct[$storeId][$productId] = $info['name'];
        }
    }

    /**
     * @param int[] $productIds
     * @param int $storeId
     * @return void
     */
    private function primeMedia(array $productIds, int $storeId): void
    {
        try {
            $store = $this->storeManager->getStore($storeId);
        } catch (NoSuchEntityException) {
            return;
        }
        /** @var \Magento\Store\Model\Store $store */
        $linkBaseUrl  = rtrim($store->getBaseUrl(UrlInterface::URL_TYPE_LINK), '/');
        $mediaBaseUrl = rtrim($store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA), '/');

        $collection = $this->productCollectionFactory->create();
        $collection->setStoreId($storeId);
        $collection->addIdFilter($productIds);
        $collection->addAttributeToSelect(['image', 'short_description']);
        $collection->addUrlRewrite();

        foreach ($collection as $product) {
            /** @var \Magento\Catalog\Model\Product $product */
            $productId = (int) $product->getId();
            $entry     = [];

            $requestPath = trim((string) $product->getData('request_path'), '/');
            if ($requestPath !== '' && $linkBaseUrl !== '') {
                $entry['url'] = $linkBaseUrl . '/' . $requestPath;
            }

            $image = (string) $product->getData('image');
            if ($image !== '' && $image !== 'no_selection' && $mediaBaseUrl !== '') {
                $entry['imageUrl'] = $mediaBaseUrl . '/catalog/product/' . ltrim($image, '/');
            }

            if ($entry !== []) {
                $this->mediaByProduct[$storeId][$productId] = $entry;
            }

            $description = $this->toPlainText((string) $product->getData('short_description'));
            if ($description !== '') {
                $this->descriptionByProduct[$storeId][$productId] = $description;
            }
        }
    }

    /**
     * @param string $raw
     * @return string
     */
    private function toPlainText(string $raw): string
    {
        $withoutDirectives = preg_replace('/\{\{[^}]*}}/', ' ', $raw) ?? $raw;
        $withoutTags       = strip_tags($withoutDirectives);
        $collapsed         = preg_replace('/\s+/', ' ', $withoutTags) ?? $withoutTags;

        return trim(html_entity_decode($collapsed, ENT_QUOTES | ENT_HTML5));
    }
}
