<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Source;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\Source\ContactDeleteMode;
use PHPUnit\Framework\TestCase;

class ContactDeleteModeTest extends TestCase
{
    private ContactDeleteMode $source;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->source = new ContactDeleteMode();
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
            [Config::CONTACT_DELETE_MODE_MANUAL, Config::CONTACT_DELETE_MODE_GDPR],
            $values
        );

        foreach ($options as $option) {
            $this->assertArrayHasKey('value', $option);
            $this->assertArrayHasKey('label', $option);
        }
    }
}
