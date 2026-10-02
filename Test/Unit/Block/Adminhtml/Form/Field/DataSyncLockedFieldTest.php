<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Block\Adminhtml\Form\Field\DataSyncLockedField;
use Yespo\Cdp\Model\Config;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Exposes the protected renderer so the disable/readonly toggle can be asserted directly.
 */
class TestableDataSyncLockedField extends DataSyncLockedField
{
    /**
     * @param AbstractElement $element
     * @return string
     */
    public function renderElement(AbstractElement $element): string
    {
        return $this->_getElementHtml($element);
    }
}

class DataSyncLockedFieldTest extends TestCase
{
    private Config&MockObject $config;
    private TestableDataSyncLockedField $field;

    /** @var array<string, mixed> */
    private array $elementData = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnCallback(
            function (string $type) {
                /** @var class-string<object> $type */
                return $this->createMock($type);
            }
        );
        ObjectManager::setInstance($objectManager);

        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();

        $this->config = $this->createMock(Config::class);
        $this->field  = new TestableDataSyncLockedField($context, $this->config);
    }

    /**
     * @return AbstractElement&MockObject
     */
    private function makeElement(): AbstractElement&MockObject
    {
        $this->elementData = [];
        $element = $this->getMockBuilder(AbstractElement::class)->disableOriginalConstructor()->getMock();
        $element->method('getElementHtml')->willReturn('<select></select>');
        $element->method('setData')->willReturnCallback(
            function (string $key, $value) use ($element) {
                $this->elementData[$key] = $value;
                return $element;
            }
        );
        return $element;
    }

    /**
     * @return void
     */
    public function testFieldIsEditableWhenSyncNeverStarted(): void
    {
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('wasDataSyncEverStarted')->willReturn(false);

        $this->field->renderElement($this->makeElement());

        $this->assertSame([], $this->elementData);
    }

    /**
     * @return void
     */
    public function testFieldIsLockedWhileDataSyncIsEnabled(): void
    {
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('wasDataSyncEverStarted')->willReturn(false);

        $this->field->renderElement($this->makeElement());

        $this->assertSame(['disabled' => true, 'readonly' => true], $this->elementData);
    }

    /**
     * The lock must survive a Disable Data sync: only a from-scratch reconnect clears the flag.
     *
     * @return void
     */
    public function testFieldStaysLockedAfterSyncIsStoppedWhenItRanBefore(): void
    {
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('wasDataSyncEverStarted')->willReturn(true);

        $this->field->renderElement($this->makeElement());

        $this->assertSame(['disabled' => true, 'readonly' => true], $this->elementData);
    }
}
