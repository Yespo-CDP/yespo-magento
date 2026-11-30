<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Backend;

use Magento\Framework\App\Config\Value as BaseValue;

/**
 * The API key is saved only by the Connect flow, never by the configuration form.
 */
class ApiKeyReadOnly extends BaseValue
{
    /**
     * @return $this
     */
    public function beforeSave(): static
    {
        $this->_dataSaveAllowed = false;

        return $this;
    }

    /**
     * @return $this
     */
    public function delete(): static
    {
        return $this;
    }
}
