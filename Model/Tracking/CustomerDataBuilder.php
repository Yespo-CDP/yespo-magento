<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Yespo\Cdp\Model\Config;

/**
 * Builds the CustomerData event.
 */
class CustomerDataBuilder extends EventBuilderBase
{
    /**
     * @param Config $config
     */
    public function __construct(
        private readonly Config $config
    ) {
    }

    /**
     * @param int $storeId
     * @param array<string, string> $identity
     * @param string|null $scCookie
     * @return array<string, mixed>
     */
    public function build(int $storeId, array $identity, ?string $scCookie = null): array
    {
        $siteId = $this->config->getSiteId($storeId);

        return [
            'GeneralInfo' => $this->buildGeneralInfo('CustomerData', $siteId, $identity, $scCookie),
        ];
    }
}
