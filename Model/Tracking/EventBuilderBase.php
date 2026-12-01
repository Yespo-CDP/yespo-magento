<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

/**
 * Common GeneralInfo block of the tracking events.
 */
abstract class EventBuilderBase
{
    /**
     * Rounds up: Yespo takes an integer quantity.
     *
     * @param float $quantity
     * @return int
     */
    protected function wholeQuantity(float $quantity): int
    {
        return $quantity > 0 ? max(1, (int) ceil($quantity)) : 0;
    }

    /**
     * @param string $eventName
     * @param string $siteId
     * @param array<string, string> $identity
     * @param string|null $scCookie
     * @return array<string, mixed>
     */
    protected function buildGeneralInfo(
        string $eventName,
        string $siteId,
        array $identity = [],
        ?string $scCookie = null
    ): array {
        $info = [
            'eventName' => $eventName,
            'siteId'    => $siteId,
            'datetime'  => (int) (microtime(true) * 1000),
        ];

        foreach (['externalCustomerId', 'user_email', 'user_name', 'user_phone'] as $key) {
            if (isset($identity[$key]) && $identity[$key] !== '') {
                $info[$key] = $identity[$key];
            }
        }

        if ($scCookie !== null && $scCookie !== '') {
            $info['cookies'] = ['sc' => $scCookie];
        }

        return $info;
    }
}
