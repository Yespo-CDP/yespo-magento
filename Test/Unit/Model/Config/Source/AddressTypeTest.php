<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Source;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\Source\AddressType;
use PHPUnit\Framework\TestCase;

class AddressTypeTest extends TestCase
{
    private AddressType $source;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->source = new AddressType();
    }

    /**
     * @return void
     */
    public function testToOptionArrayReturnsTwoExpectedValueLabelPairs(): void
    {
        $options = $this->source->toOptionArray();

        $this->assertCount(2, $options);

        $values = array_map(static fn (array $option): string => $option['value'], $options);
        $this->assertSame(
            [Config::ADDRESS_TYPE_BILLING, Config::ADDRESS_TYPE_SHIPPING],
            $values
        );

        foreach ($options as $option) {
            $this->assertArrayHasKey('value', $option);
            $this->assertArrayHasKey('label', $option);
        }
    }
}
