<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Block\Adminhtml\Form\Field\OrderStatusMapping;
use Yespo\Cdp\Model\Config;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Escaper;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Test double that short-circuits the heavy FieldArray render so the lock logic in
 * {@see OrderStatusMapping::_getElementHtml()} can be exercised in isolation.
 */
class TestableOrderStatusMapping extends OrderStatusMapping
{
    public string $stubHtml = '<div><table id="the-grid">rows</table></div>';

    /**
     * @return string
     */
    protected function _toHtml(): string
    {
        return $this->stubHtml;
    }

    /**
     * @param AbstractElement $element
     * @return string
     */
    public function renderElement(AbstractElement $element): string
    {
        return $this->_getElementHtml($element);
    }
}

class OrderStatusMappingTest extends TestCase
{
    private Config&MockObject $config;
    private TestableOrderStatusMapping $block;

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

        $escaper = $this->createMock(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);

        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getEscaper')->willReturn($escaper);

        $this->config = $this->createMock(Config::class);
        $this->block  = new TestableOrderStatusMapping($context, $this->config);
    }

    /**
     * @return AbstractElement&MockObject
     */
    private function makeElement(): AbstractElement&MockObject
    {
        return $this->getMockBuilder(AbstractElement::class)
            ->disableOriginalConstructor()
            ->getMock();
    }

    /**
     * @return void
     */
    public function testGridIsRenderedUnchangedWhenSyncNeverStarted(): void
    {
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('wasDataSyncEverStarted')->willReturn(false);

        $element = $this->makeElement();
        $element->expects($this->never())->method('setData')->with('disabled', true);

        $this->assertSame($this->block->stubHtml, $this->block->renderElement($element));
    }

    /**
     * @return void
     */
    public function testGridIsDisabledWithNoteWhileDataSyncIsEnabled(): void
    {
        $this->config->method('isDataSyncEnabled')->willReturn(true);

        $element = $this->makeElement();
        $element->expects($this->once())->method('setData')->with('disabled', true);

        $html = $this->block->renderElement($element);

        $this->assertStringContainsString($this->block->stubHtml, $html);
        $this->assertStringContainsString('Locked because the historical import has been started', $html);
    }

    /**
     * The lock must survive a Disable Data sync: enabled is false but the import has run before.
     *
     * @return void
     */
    public function testGridStaysLockedAfterSyncIsStoppedWhenItRanBefore(): void
    {
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('wasDataSyncEverStarted')->willReturn(true);

        $element = $this->makeElement();
        $element->expects($this->once())->method('setData')->with('disabled', true);

        $html = $this->block->renderElement($element);

        $this->assertStringContainsString('Locked because the historical import has been started', $html);
    }
}
