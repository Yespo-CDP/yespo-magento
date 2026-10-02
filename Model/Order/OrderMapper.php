<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;

/**
 * Class OrderMapper
 * @package Yespo\Cdp\Model\Order
 */
class OrderMapper
{
    private const TYPE_CONFIGURABLE = 'configurable';
    private const TYPE_BUNDLE       = 'bundle';
    private const TYPE_GROUPED      = 'grouped';

    /**
     * OrderMapper constructor.
     * @param OrderStatusMapper $orderStatusMapper
     * @param OrderProductDataResolver $productDataResolver
     * @param DownloadablePurchasedLinksResolver $downloadableLinksResolver
     */
    public function __construct(
        private readonly OrderStatusMapper $orderStatusMapper,
        private readonly OrderProductDataResolver $productDataResolver,
        private readonly DownloadablePurchasedLinksResolver $downloadableLinksResolver
    ) {
    }

    /**
     * @param Order $order
     * @return array<string, mixed>
     * @throws NoSuchEntityException
     */
    public function map(Order $order): array
    {
        $storeId = (int) $order->getStoreId();
        $lines   = $this->buildLineItems($order, $storeId);

        $data = [
            'externalOrderId'   => (string) $order->getIncrementId(),
            'totalCost'         => (float) $order->getGrandTotal(),
            'status'            => $this->orderStatusMapper->resolve((string) $order->getStatus(), $storeId),
            'statusDescription' => $this->resolveStatusDescription($order),
            'date'              => $this->formatDate((string) $order->getCreatedAt()),
            'currency'          => (string) $order->getOrderCurrencyCode(),
            'email'             => (string) $order->getCustomerEmail(),
            'shipping'          => (float) $order->getShippingAmount(),
            'discount'          => abs((float) $order->getDiscountAmount()),
            'taxes'             => (float) $order->getTaxAmount(),
        ];

        $billingAddress = $order->getBillingAddress();
        if ($billingAddress !== null) {
            $data['phone']     = (string) $billingAddress->getTelephone();
            $data['firstName'] = (string) $billingAddress->getFirstname();
            $data['lastName']  = (string) $billingAddress->getLastname();
        }

        $deliveryAddress = $this->resolveDeliveryAddress($order);
        if ($deliveryAddress !== '') {
            $data['deliveryAddress'] = $deliveryAddress;
        }

        $shippingDescription = (string) $order->getShippingDescription();
        if ($shippingDescription !== '') {
            $data['deliveryMethod'] = $shippingDescription;
        }

        $paymentMethod = $this->resolvePaymentMethodTitle($order);
        if ($paymentMethod !== '') {
            $data['paymentMethod'] = $paymentMethod;
        }

        if ($lines['items'] !== []) {
            $data['items'] = $lines['items'];
        }

        $customerId = (int) $order->getCustomerId();
        if ($customerId > 0) {
            $data['externalCustomerId'] = (string) $customerId;
        }

        return $data;
    }

    /**
     * @param Order $order
     * @param int $storeId
     * @return array[]
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    private function buildLineItems(Order $order, int $storeId): array
    {
        $visibleItems = $order->getAllVisibleItems();

        $productIds = [];
        foreach ($visibleItems as $visible) {
            $productIds[] = (int) $visible->getProductId();
            foreach ($visible->getChildrenItems() as $child) {
                $productIds[] = (int) $child->getProductId();
            }
            $groupedParentId = $this->groupedParentId($visible);
            if ($groupedParentId !== null) {
                $productIds[] = $groupedParentId;
            }
        }
        $this->productDataResolver->prime($productIds, $storeId);
        $this->downloadableLinksResolver->prime([(int) $order->getId()], $storeId);

        $items = [];

        foreach ($visibleItems as $visible) {
            /** @var OrderItem $visible */
            $type       = (string) $visible->getProductType();
            $parentId   = (int) $visible->getProductId();
            $selectText = $this->selectionsToText($this->collectSelections($visible));

            if ($type === self::TYPE_CONFIGURABLE) {
                $children = $visible->getChildrenItems();
                $child    = $children === [] ? null : reset($children);
                $simpleId = $child instanceof OrderItem ? (int) $child->getProductId() : $parentId;

                $items[] = $this->makeItem(
                    $simpleId,
                    $this->configurableVariantName($visible),
                    (float) $visible->getQtyOrdered(),
                    (float) $visible->getPrice(),
                    $this->productDataResolver->category($simpleId, $parentId),
                    $this->productDataResolver->url($parentId),
                    $this->productDataResolver->imageUrl($simpleId) ?? $this->productDataResolver->imageUrl($parentId),
                    $this->descriptionFor($selectText, $simpleId, $parentId)
                );
                continue;
            }

            if ($type === self::TYPE_BUNDLE && $visible->getChildrenItems() !== []) {
                foreach ($visible->getChildrenItems() as $child) {
                    /** @var OrderItem $child */
                    $childId = (int) $child->getProductId();
                    $items[] = $this->makeItem(
                        $childId,
                        (string) $child->getName(),
                        (float) $child->getQtyOrdered(),
                        (float) $child->getPrice(),
                        $this->productDataResolver->category($childId, $parentId),
                        $this->productDataResolver->url($childId) ?? $this->productDataResolver->url($parentId),
                        $this->productDataResolver->imageUrl($childId) ?? $this->productDataResolver->imageUrl($parentId),
                        $this->descriptionFor($selectText, $childId, $parentId)
                    );
                }
                continue;
            }

            $groupedParentId = $this->groupedParentId($visible);
            $downloads       = $this->downloadableLinksResolver->forOrderItem((int) $visible->getItemId());

            if ($downloads !== []) {
                $downloadTitles = array_values(array_filter(array_map(
                    static fn (array $link): string => $link['title'],
                    $downloads
                )));
                if ($downloadTitles !== []) {
                    $selectText = $selectText === ''
                        ? 'Downloads: ' . implode(', ', $downloadTitles)
                        : $selectText . '; Downloads: ' . implode(', ', $downloadTitles);
                }
            }

            $items[] = $this->makeItem(
                $parentId,
                (string) $visible->getName(),
                (float) $visible->getQtyOrdered(),
                (float) $visible->getPrice(),
                $this->productDataResolver->category($parentId, $groupedParentId),
                $this->productDataResolver->url($parentId)
                    ?? ($groupedParentId !== null ? $this->productDataResolver->url($groupedParentId) : null),
                $this->productDataResolver->imageUrl($parentId)
                    ?? ($groupedParentId !== null ? $this->productDataResolver->imageUrl($groupedParentId) : null),
                $this->descriptionFor($selectText, $parentId, $groupedParentId)
            );
        }

        return ['items' => $items];
    }

    /**
     * @param int $productId
     * @param string $name
     * @param float $quantity
     * @param float $cost
     * @param string $category
     * @param string|null $url
     * @param string|null $imageUrl
     * @param string $description
     * @return array<string, mixed>
     */
    private function makeItem(
        int $productId,
        string $name,
        float $quantity,
        float $cost,
        string $category,
        ?string $url,
        ?string $imageUrl,
        string $description
    ): array {
        $item = [
            'externalItemId' => (string) $productId,
            'name'           => $name,
            'category'       => $category,
            'quantity'       => $quantity,
            'cost'           => $cost,
        ];
        if ($url !== null && $url !== '') {
            $item['url'] = $url;
        }
        if ($imageUrl !== null && $imageUrl !== '') {
            $item['imageUrl'] = $imageUrl;
        }
        if ($description !== '') {
            $item['description'] = $description;
        }

        return $item;
    }

    /**
     * @param OrderItem $item
     * @return array{
     *     variant: array<string, string>,
     *     bundle: array<string, list<string>>
     * }
     */
    private function collectSelections(OrderItem $item): array
    {
        $result = ['variant' => [], 'bundle' => []];

        $options = $item->getProductOptions();
        if (!is_array($options)) {
            return $result;
        }

        /** @var array<int, array<string, mixed>> $attributesInfo */
        $attributesInfo = is_array($options['attributes_info'] ?? null) ? $options['attributes_info'] : [];
        foreach ($attributesInfo as $attribute) {
            if (!is_array($attribute)) {
                continue;
            }
            $label = trim((string) ($attribute['label'] ?? ''));
            $value = trim((string) ($attribute['value'] ?? ''));
            if ($label !== '' && $value !== '') {
                $result['variant'][$label] = $value;
            }
        }

        /** @var array<int, array<string, mixed>> $bundleOptions */
        $bundleOptions = is_array($options['bundle_options'] ?? null) ? $options['bundle_options'] : [];
        foreach ($bundleOptions as $option) {
            if (!is_array($option)) {
                continue;
            }
            $label  = trim((string) ($option['label'] ?? ''));
            $values = [];
            /** @var array<int, array<string, mixed>> $optionValues */
            $optionValues = is_array($option['value'] ?? null) ? $option['value'] : [];
            foreach ($optionValues as $value) {
                if (is_array($value) && isset($value['title'])) {
                    $title = trim((string) $value['title']);
                    if ($title !== '') {
                        $values[] = $title;
                    }
                }
            }
            if ($label !== '' && $values !== []) {
                $result['bundle'][$label] = $values;
            }
        }

        return $result;
    }

    /**
     * @param array{
     *     variant: array<string, string>,
     *     bundle: array<string, list<string>>
     * } $selection
     * @return string
     */
    private function selectionsToText(array $selection): string
    {
        $parts = [];
        foreach ($selection['variant'] as $label => $value) {
            $parts[] = $label . ': ' . $value;
        }
        foreach ($selection['bundle'] as $label => $values) {
            $parts[] = $label . ': ' . implode(', ', $values);
        }

        return implode('; ', $parts);
    }

    /**
     * @param OrderItem $item
     * @return string
     */
    private function configurableVariantName(OrderItem $item): string
    {
        $options = $item->getProductOptions();
        if (is_array($options)) {
            $simpleName = trim((string) ($options['simple_name'] ?? ''));
            if ($simpleName !== '') {
                return $simpleName;
            }
        }

        return (string) $item->getName();
    }

    /**
     * @param int $productId
     * @param int|null $fallbackProductId
     * @return string
     */
    private function shortDescriptionFor(int $productId, ?int $fallbackProductId = null): string
    {
        $description = $this->productDataResolver->shortDescription($productId);
        if (($description === null || $description === '') && $fallbackProductId !== null) {
            $description = $this->productDataResolver->shortDescription($fallbackProductId);
        }

        return $description ?? '';
    }

    /**
     * @param string $selectionText
     * @param int $productId
     * @param int|null $fallbackProductId
     * @return string
     */
    private function descriptionFor(string $selectionText, int $productId, ?int $fallbackProductId = null): string
    {
        return $selectionText !== '' ? $selectionText : $this->shortDescriptionFor($productId, $fallbackProductId);
    }

    /**
     * @param OrderItem $item
     * @return int|null
     */
    private function groupedParentId(OrderItem $item): ?int
    {
        $options = $item->getProductOptions();
        if (!is_array($options)) {
            return null;
        }

        $config = $options['super_product_config'] ?? null;
        if (!is_array($config)) {
            return null;
        }

        $parentId = (int) ($config['product_id'] ?? 0);
        if ((string) ($config['product_type'] ?? '') !== self::TYPE_GROUPED || $parentId <= 0) {
            return null;
        }

        return $parentId;
    }

    /**
     * @param Order $order
     * @return string
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function resolveStatusDescription(Order $order): string
    {
        $label = trim((string) $order->getStatusLabel());
        return $label !== '' ? $label : (string) $order->getStatus();
    }

    /**
     * @param Order $order
     * @return string
     */
    private function resolveDeliveryAddress(Order $order): string
    {
        $address = $order->getShippingAddress() ?? $order->getBillingAddress();
        if ($address === null) {
            return '';
        }

        $street = $address->getStreet();
        $parts  = array_merge(
            is_array($street) ? array_map('strval', $street) : [],
            [
                (string) $address->getCity(),
                (string) $address->getRegion(),
                (string) $address->getPostcode(),
                (string) $address->getCountryId(),
            ]
        );
        $parts = array_values(array_filter(
            array_map('trim', $parts),
            static fn (string $part): bool => $part !== ''
        ));

        return implode(', ', $parts);
    }

    /**
     * @param Order $order
     * @return string
     */
    private function resolvePaymentMethodTitle(Order $order): string
    {
        $payment = $order->getPayment();
        if (!$payment instanceof \Magento\Sales\Model\Order\Payment) {
            return '';
        }

        try {
            $methodInstance = $payment->getMethodInstance();
            $title          = $methodInstance->getTitle();
            if ($title !== '') {
                return $title;
            }
        } catch (\Throwable) {

        }

        return (string) $payment->getMethod();
    }

    /**
     * @param string $createdAt
     * @return string ISO 8601 UTC, e.g. 2026-08-29T13:10:49Z
     */
    private function formatDate(string $createdAt): string
    {
        $timestamp = strtotime($createdAt);
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp !== false ? $timestamp : time());
    }
}
