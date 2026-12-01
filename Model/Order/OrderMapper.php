<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\ContactNameValidator;
use Yespo\Cdp\Model\PhoneNormalizer;
use Yespo\Cdp\Model\Pricing\ShopperPrice;
use Yespo\Cdp\Model\Product\BundleSplitter;
use Yespo\Cdp\Model\Product\ProductKeyResolver;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\Sales\Model\Order\Payment;

/**
 * Maps a Magento order to a Yespo order.
 */
class OrderMapper
{
    private const TYPE_CONFIGURABLE = 'configurable';
    private const TYPE_BUNDLE       = 'bundle';
    private const TYPE_GROUPED      = 'grouped';
    private const SKIPPED_LOG_LIMIT = 50;

    /**
     * @var array<int, array<string, string>>
     */
    private array $statusLabels = [];

    /**
     * @param OrderStatusMapper $orderStatusMapper
     * @param OrderProductDataResolver $productDataResolver
     * @param DownloadablePurchasedLinksResolver $downloadableLinksResolver
     * @param ProductKeyResolver $productKeyResolver
     * @param BundleSplitter $bundleSplitter
     * @param ShopperPrice $shopperPrice
     * @param State $appState
     * @param Logger $logger
     * @param Config $config
     * @param PhoneNormalizer $phoneNormalizer
     * @param ContactNameValidator $nameValidator
     */
    public function __construct(
        private readonly OrderStatusMapper $orderStatusMapper,
        private readonly OrderProductDataResolver $productDataResolver,
        private readonly DownloadablePurchasedLinksResolver $downloadableLinksResolver,
        private readonly ProductKeyResolver $productKeyResolver,
        private readonly BundleSplitter $bundleSplitter,
        private readonly ShopperPrice $shopperPrice,
        private readonly State $appState,
        private readonly Logger $logger,
        private readonly Config $config,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly ContactNameValidator $nameValidator
    ) {
    }

    /**
     * @param Order $order
     * @return bool
     */
    public function isSyncable(Order $order): bool
    {
        return $this->orderStatusMapper->isMapped((string) $order->getStatus());
    }

    /**
     * @param list<Order> $orders
     * @return void
     */
    public function logSkipped(array $orders): void
    {
        if ($orders === []) {
            return;
        }

        $listed = array_map(
            static fn (Order $order): string => sprintf('#%s (%s)', $order->getIncrementId(), $order->getStatus()),
            array_slice($orders, 0, self::SKIPPED_LOG_LIMIT)
        );
        $rest = count($orders) - count($listed);
        $this->logger->info(sprintf(
            'Yespo CDP: skipped %d order(s), status not in Order status mapping: %s%s',
            count($orders),
            implode(', ', $listed),
            $rest > 0 ? sprintf(' and %d more', $rest) : ''
        ));
    }

    /**
     * @param Order $order
     * @return array<string, mixed>
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function map(Order $order): array
    {
        $storeId = (int) $order->getStoreId();
        $withTax = $this->shopperPrice->ordersIncludeTax($storeId);
        $lines   = $this->buildLineItems($order, $storeId, $withTax);

        $data = [
            'externalOrderId'   => (string) $order->getIncrementId(),
            'totalCost'         => (float) $order->getGrandTotal(),
            'status'            => $this->orderStatusMapper->resolve((string) $order->getStatus()),
            'statusDescription' => $this->resolveStatusDescription($order),
            'date'              => $this->formatDate((string) $order->getCreatedAt()),
            'currency'          => (string) $order->getOrderCurrencyCode(),
            'email'             => mb_strtolower(trim((string) $order->getCustomerEmail())),
            'shipping'          => $withTax ? (float) $order->getShippingInclTax() : (float) $order->getShippingAmount(),
            'discount'          => abs((float) $order->getDiscountAmount()),
            'taxes'             => (float) $order->getTaxAmount(),
        ];

        $billingAddress = $order->getBillingAddress();
        if ($billingAddress !== null) {
            $phone = $this->config->isSyncPhoneEnabled($storeId)
                ? $this->phoneNormalizer->normalize((string) $billingAddress->getTelephone())
                : '';
            if ($phone !== '') {
                $data['phone'] = $phone;
            }
            $firstName = $this->nameValidator->sanitize((string) $billingAddress->getFirstname(), true);
            if ($firstName !== null) {
                $data['firstName'] = $firstName;
            }
            $lastName = $this->nameValidator->sanitize((string) $billingAddress->getLastname(), false);
            if ($lastName !== null) {
                $data['lastName'] = $lastName;
            }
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
     * @return void
     */
    public function resetCaches(): void
    {
        $this->productDataResolver->reset();
        $this->downloadableLinksResolver->reset();
    }

    /**
     * @param Order $order
     * @param int $storeId
     * @param bool $withTax
     * @return array{items: list<array<string, mixed>>}
     * @throws NoSuchEntityException
     */
    private function buildLineItems(Order $order, int $storeId, bool $withTax): array
    {
        $visibleItems = $order->getAllVisibleItems();

        $this->productDataResolver->prime($this->collectProductIds($visibleItems), $storeId);
        $this->downloadableLinksResolver->prime([(int) $order->getId()], $storeId);

        $items = [];

        foreach ($visibleItems as $visible) {
            /** @var OrderItem $visible */
            $type       = (string) $visible->getProductType();
            $selectText = $this->selectionsToText($this->collectSelections($visible));

            if ($type === self::TYPE_CONFIGURABLE) {
                $items[] = $this->configurableItem($visible, $selectText, $withTax);
            } elseif ($type === self::TYPE_BUNDLE && $visible->getChildrenItems() !== []) {
                array_push($items, ...$this->bundleItems($visible, $selectText, $withTax));
            } else {
                $items[] = $this->plainItem($visible, $selectText, $withTax);
            }
        }

        return ['items' => $items];
    }

    /**
     * @param OrderItem[] $visibleItems
     * @return int[]
     */
    private function collectProductIds(array $visibleItems): array
    {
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

        return $productIds;
    }

    /**
     * @param OrderItem $visible
     * @param string $selectText
     * @param bool $withTax
     * @return array<string, mixed>
     */
    private function configurableItem(OrderItem $visible, string $selectText, bool $withTax): array
    {
        $parentId = (int) $visible->getProductId();
        $simpleId = (int) $this->productKeyResolver->resolveFromOrderItem($visible);

        return $this->makeItem(
            $simpleId,
            $this->configurableVariantName($visible),
            (float) $visible->getQtyOrdered(),
            OrderItemNetPrice::unitPrice($visible, $withTax),
            $this->productDataResolver->category($simpleId, $parentId),
            $this->productDataResolver->url($parentId),
            $this->productDataResolver->imageUrl($simpleId) ?? $this->productDataResolver->imageUrl($parentId),
            $this->descriptionFor($selectText, $simpleId, $parentId)
        );
    }

    /**
     * @param OrderItem $visible
     * @param string $selectText
     * @param bool $withTax
     * @return list<array<string, mixed>>
     */
    private function bundleItems(OrderItem $visible, string $selectText, bool $withTax): array
    {
        $parentId   = (int) $visible->getProductId();
        $bundleNote = sprintf('Part of bundle "%s"', (string) $visible->getName());
        $items      = [];
        foreach ($this->bundleSplitter->fromOrderItem($visible, $withTax) as $line) {
            $childId = $line->productId;
            $items[] = $this->makeItem(
                $childId,
                $line->name,
                $line->qty,
                $line->unitPrice,
                $this->productDataResolver->category($childId, $parentId),
                $this->productDataResolver->url($childId) ?? $this->productDataResolver->url($parentId),
                $this->productDataResolver->imageUrl($childId) ?? $this->productDataResolver->imageUrl($parentId),
                $selectText !== '' ? $bundleNote . '; ' . $selectText : $bundleNote
            );
        }

        return $items;
    }

    /**
     * @param OrderItem $visible
     * @param string $selectText
     * @param bool $withTax
     * @return array<string, mixed>
     */
    private function plainItem(OrderItem $visible, string $selectText, bool $withTax): array
    {
        $parentId        = (int) $visible->getProductId();
        $groupedParentId = $this->groupedParentId($visible);
        $downloadTitles  = array_values(array_filter(array_map(
            static fn (array $link): string => $link['title'],
            $this->downloadableLinksResolver->forOrderItem((int) $visible->getItemId())
        )));
        if ($downloadTitles !== []) {
            $selectText = ($selectText === '' ? '' : $selectText . '; ') . 'Downloads: ' . implode(', ', $downloadTitles);
        }

        return $this->makeItem(
            $parentId,
            (string) $visible->getName(),
            (float) $visible->getQtyOrdered(),
            OrderItemNetPrice::unitPrice($visible, $withTax),
            $this->productDataResolver->category($parentId, $groupedParentId),
            $this->productDataResolver->url($parentId)
                ?? ($groupedParentId !== null ? $this->productDataResolver->url($groupedParentId) : null),
            $this->productDataResolver->imageUrl($parentId)
                ?? ($groupedParentId !== null ? $this->productDataResolver->imageUrl($groupedParentId) : null),
            $this->descriptionFor($selectText, $parentId, $groupedParentId)
        );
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

        $result['variant'] = $this->variantSelections($options);
        $result['bundle']  = $this->bundleSelections($options);

        return $result;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    private function variantSelections(array $options): array
    {
        $variant = [];
        /** @var array<int, array<string, mixed>> $attributesInfo */
        $attributesInfo = is_array($options['attributes_info'] ?? null) ? $options['attributes_info'] : [];
        foreach ($attributesInfo as $attribute) {
            if (!is_array($attribute)) {
                continue;
            }
            $label = trim((string) ($attribute['label'] ?? ''));
            $value = trim((string) ($attribute['value'] ?? ''));
            if ($label !== '' && $value !== '') {
                $variant[$label] = $value;
            }
        }

        return $variant;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, list<string>>
     */
    private function bundleSelections(array $options): array
    {
        $bundle = [];
        /** @var array<int, array<string, mixed>> $bundleOptions */
        $bundleOptions = is_array($options['bundle_options'] ?? null) ? $options['bundle_options'] : [];
        foreach ($bundleOptions as $option) {
            if (!is_array($option)) {
                continue;
            }
            $label  = trim((string) ($option['label'] ?? ''));
            $values = $this->optionTitles($option);
            if ($label !== '' && $values !== []) {
                $bundle[$label] = $values;
            }
        }

        return $bundle;
    }

    /**
     * @param array<string, mixed> $option
     * @return list<string>
     */
    private function optionTitles(array $option): array
    {
        $titles = [];
        /** @var array<int, array<string, mixed>> $optionValues */
        $optionValues = is_array($option['value'] ?? null) ? $option['value'] : [];
        foreach ($optionValues as $value) {
            $title = is_array($value) && isset($value['title']) ? trim((string) $value['title']) : '';
            if ($title !== '') {
                $titles[] = $title;
            }
        }

        return $titles;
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
     * @throws \Exception
     */
    private function statusLabel(Order $order): string
    {
        try {
            return (string) $order->getStatusLabel();
        } catch (LocalizedException) {
            return (string) $this->appState->emulateAreaCode(
                Area::AREA_FRONTEND,
                static fn (): mixed => $order->getStatusLabel()
            );
        }
    }

    /**
     * @param Order $order
     * @return string
     * @throws LocalizedException
     */
    private function resolveStatusDescription(Order $order): string
    {
        $status  = (string) $order->getStatus();
        $storeId = (int) $order->getStoreId();
        if (!isset($this->statusLabels[$storeId][$status])) {
            $label = trim($this->statusLabel($order));
            $this->statusLabels[$storeId][$status] = $label !== '' ? $label : $status;
        }

        return $this->statusLabels[$storeId][$status];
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
        if (!$payment instanceof Payment) {
            return '';
        }

        try {
            $methodInstance = $payment->getMethodInstance();
            $title          = $methodInstance->getTitle();
            if ($title !== '') {
                return $title;
            }
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf('Payment method title of order %s unavailable: %s', $order->getIncrementId(), $e->getMessage()));
        }

        return (string) $payment->getMethod();
    }

    /**
     * @param string $createdAt
     * @return string
     */
    private function formatDate(string $createdAt): string
    {
        $timestamp = strtotime($createdAt);
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp !== false ? $timestamp : time());
    }
}
