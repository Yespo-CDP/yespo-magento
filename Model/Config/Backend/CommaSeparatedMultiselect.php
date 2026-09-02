<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Backend;

use Magento\Framework\App\Config\Value;

/**
 * Class CommaSeparatedMultiselect
 * @package Yespo\Cdp\Model\Config\Backend
 */
class CommaSeparatedMultiselect extends Value
{
    /**
     * @return $this
     */
    public function beforeSave()
    {
        $value = $this->getData('value');
        if (is_array($value)) {
            $this->setValue(implode(',', array_filter($value, static fn ($item): bool => $item !== '')));
        }
        return parent::beforeSave();
    }
}
