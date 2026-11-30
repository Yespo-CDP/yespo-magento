<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Product;

/**
 * One bundle component as reported to Yespo.
 */
class BundleLine
{
    /**
     * @param int $productId
     * @param string $name
     * @param float $qty
     * @param float $unitPrice
     */
    public function __construct(
        public readonly int $productId,
        public readonly string $name,
        public readonly float $qty,
        public readonly float $unitPrice
    ) {
    }
}
