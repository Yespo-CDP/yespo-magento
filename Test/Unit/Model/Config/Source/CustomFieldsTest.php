<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Source;

use Yespo\Cdp\Model\Config\Source\CustomFields;
use Yespo\Cdp\Model\Contact\CustomFieldRegistry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomFieldsTest extends TestCase
{
    private CustomFieldRegistry&MockObject $registry;
    private CustomFields $source;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->registry = $this->createMock(CustomFieldRegistry::class);
        $this->source    = new CustomFields($this->registry);
    }

    /**
     * @return void
     */
    public function testToOptionArrayMapsRegistryFieldsToValueLabelPairs(): void
    {
        $this->registry->method('getFields')->willReturn([
            ['id' => 10, 'name' => 'Custom10', 'type' => 'textfield'],
            ['id' => 11, 'name' => 'Custom11', 'type' => 'date'],
        ]);

        $this->assertSame(
            [
                ['value' => '10', 'label' => 'Custom10 (10)'],
                ['value' => '11', 'label' => 'Custom11 (11)'],
            ],
            $this->source->toOptionArray()
        );
    }

    /**
     * @return void
     */
    public function testToOptionArrayReturnsEmptyArrayWhenRegistryEmpty(): void
    {
        $this->registry->method('getFields')->willReturn([]);

        $this->assertSame([], $this->source->toOptionArray());
    }

    /**
     * @return void
     */
    public function testGetCommentTextReturnsExpectedStaticString(): void
    {
        $this->assertSame(
            'List loaded from Yespo (contact additional fields defined in your account). Enable the integration '
            . 'and save credentials, then click Refresh Options above to load available fields.',
            $this->source->getCommentText('')
        );
    }
}
