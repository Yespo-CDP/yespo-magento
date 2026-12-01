<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Product;

use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable\Product\Collection;

/**
 * Children collection of a configurable product for unit tests: records the calls, returns the given children.
 */
class RecordingChildCollection extends Collection
{
    /** @var list<string> */
    public array $selected = [];

    /** @var list<array{0: string, 1: mixed}> */
    public array $filters = [];

    public int $loads = 0;

    /** @var array<string, mixed> */
    private array $recordedFlags = [];

    /**
     * @param array<int, Product> $children
     */
    public function __construct(private readonly array $children)
    {
    }

    /**
     * @param mixed $attribute
     * @param bool|string $joinType
     * @return $this
     */
    public function addAttributeToSelect($attribute, $joinType = false)
    {
        $this->selected = array_merge($this->selected, (array) $attribute);
        return $this;
    }

    /**
     * @param mixed $attribute
     * @param mixed $condition
     * @param string $joinType
     * @return $this
     */
    public function addAttributeToFilter($attribute, $condition = null, $joinType = 'inner')
    {
        $this->filters[] = [(string) $attribute, $condition];
        return $this;
    }

    /**
     * @return $this
     */
    public function addFilterByRequiredOptions()
    {
        return $this;
    }

    /**
     * @param mixed $storeId
     * @return $this
     */
    public function setStoreId($storeId)
    {
        return $this;
    }

    /**
     * @param string $flag
     * @param mixed $value
     * @return $this
     */
    public function setFlag($flag, $value = null)
    {
        $this->recordedFlags[$flag] = $value ?? true;
        return $this;
    }

    /**
     * @param string $flag
     * @return bool
     */
    public function hasFlag($flag)
    {
        return isset($this->recordedFlags[$flag]);
    }

    /**
     * @return array<int, Product>
     */
    public function getItems()
    {
        $this->loads++;
        return $this->children;
    }
}
