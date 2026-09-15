<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Source;

use Yespo\Cdp\Model\Contact\CustomFieldRegistry;
use Magento\Config\Model\Config\CommentInterface;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Class CustomFields
 * @package Yespo\Cdp\Model\Config\Source
 */
class CustomFields implements OptionSourceInterface, CommentInterface
{
    /**
     * @param CustomFieldRegistry $registry
     */
    public function __construct(
        private readonly CustomFieldRegistry $registry
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        $options = [];
        foreach ($this->registry->getFields() as $field) {
            $options[] = [
                'value' => (string) $field['id'],
                'label' => sprintf('%s (%d)', $field['name'], $field['id']),
            ];
        }

        return $options;
    }

    /**
     * @param string $currentValue
     * @return string
     */
    public function getCommentText($currentValue): string
    {
        return (string) __(
            'List loaded from Yespo (contact additional fields defined in your account). Enable the integration '
            . 'and save credentials, then click Refresh Options above to load available fields.'
        );
    }
}
