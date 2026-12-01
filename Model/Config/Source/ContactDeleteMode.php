<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Source;

use Yespo\Cdp\Model\Config;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Phrase;

/**
 * Options for deleting a customer in Yespo.
 */
class ContactDeleteMode implements OptionSourceInterface
{
    /**
     * @return array<int, array{value: string, label: Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => Config::CONTACT_DELETE_MODE_MANUAL, 'label' => __('Manual Delete (soft, recoverable)')],
            ['value' => Config::CONTACT_DELETE_MODE_GDPR, 'label' => __('GDPR Erase (permanent, anonymizes orders)')],
        ];
    }
}
