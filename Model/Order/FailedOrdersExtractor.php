<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

/**
 * Reads the rejected orders from an orders response.
 */
class FailedOrdersExtractor
{
    /**
     * @param array<mixed> $response
     * @return list<array<string, mixed>>
     */
    public function extract(array $response): array
    {
        $failedOrders = $response['failedOrders'] ?? null;
        if (!is_array($failedOrders) || $failedOrders === []) {
            return [];
        }
        if (isset($failedOrders['error']) || isset($failedOrders['order'])) {
            /** @var array<string, mixed> $failedOrders */
            return [$failedOrders];
        }

        $result = [];
        foreach ($failedOrders as $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $result[] = $entry;
            }
        }
        return $result;
    }

    /**
     * @param list<array<string, mixed>> $failedOrders
     * @return string
     */
    public function describe(array $failedOrders): string
    {
        $errors = [];
        foreach ($failedOrders as $entry) {
            $error = $entry['error'] ?? null;
            $errors[] = is_scalar($error) && (string) $error !== ''
                ? (string) $error
                : (string) json_encode($entry, JSON_UNESCAPED_UNICODE);
        }

        return mb_substr(implode('; ', array_unique($errors)), 0, 1000, 'UTF-8');
    }

    /**
     * @param list<array<string, mixed>> $failedOrders
     * @return string
     */
    public function describeErrors(array $failedOrders): string
    {
        $errors = [];
        foreach ($failedOrders as $entry) {
            $error    = $entry['error'] ?? null;
            $errors[] = is_scalar($error) && (string) $error !== '' ? (string) $error : 'no error text';
        }

        return mb_substr(implode('; ', array_unique($errors)), 0, 1000, 'UTF-8');
    }
}
