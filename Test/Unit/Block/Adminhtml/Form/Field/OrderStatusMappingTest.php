<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Block\Adminhtml\Form\Field\MagentoOrderStatusColumn;
use Yespo\Cdp\Block\Adminhtml\Form\Field\YespoOrderStatusColumn;
use Yespo\Cdp\Model\Config;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\DataObject;
use Magento\Framework\Escaper;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\View\LayoutInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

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

        $magentoRenderer = $this->createMock(MagentoOrderStatusColumn::class);
        $magentoRenderer->method('calcOptionHash')->willReturnCallback(static fn (string $value): string => 'm-' . $value);
        $yespoRenderer = $this->createMock(YespoOrderStatusColumn::class);
        $yespoRenderer->method('calcOptionHash')->willReturnCallback(static fn (string $value): string => 'y-' . $value);
        $layout = $this->createMock(LayoutInterface::class);
        $layout->method('createBlock')->willReturnCallback(
            static fn (string $type) => $type === MagentoOrderStatusColumn::class ? $magentoRenderer : $yespoRenderer
        );

        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getEscaper')->willReturn($escaper);
        $context->method('getLayout')->willReturn($layout);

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
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->config->method('wasDataSyncEverStartedRaw')->willReturn(false);

        $element = $this->makeElement();
        $element->expects($this->never())->method('setData')->with('disabled', true);

        $this->assertSame($this->block->stubHtml, $this->block->renderElement($element));
    }

    /**
     * @return void
     */
    public function testGridIsDisabledWithNoteWhileDataSyncIsEnabled(): void
    {
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);

        $element = $this->makeElement();
        $element->expects($this->once())->method('setData')->with('disabled', true);

        $html = $this->block->renderElement($element);

        $this->assertStringContainsString($this->block->stubHtml, $html);
        $this->assertStringContainsString('Locked because the historical import has been started', $html);
    }

    /**
     * @return void
     */
    public function testGridStaysLockedAfterSyncIsStoppedWhenItRanBefore(): void
    {
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->config->method('wasDataSyncEverStartedRaw')->willReturn(true);

        $element = $this->makeElement();
        $element->expects($this->once())->method('setData')->with('disabled', true);

        $html = $this->block->renderElement($element);

        $this->assertStringContainsString('Locked because the historical import has been started', $html);
    }

    /**
     * @return void
     */
    public function testGridHasAMagentoAndAYespoStatusColumn(): void
    {
        $this->block->prepareToRender();

        $columns = $this->block->getColumns();
        $this->assertSame(['magento_status', 'yespo_status'], array_keys($columns));
        $this->assertInstanceOf(MagentoOrderStatusColumn::class, $columns['magento_status']['renderer']);
        $this->assertInstanceOf(YespoOrderStatusColumn::class, $columns['yespo_status']['renderer']);
    }

    /**
     * @return void
     */
    public function testSavedRowPreselectsBothStatuses(): void
    {
        $row = new DataObject(['magento_status' => 'complete', 'yespo_status' => 'DELIVERED']);

        $this->block->prepareArrayRow($row);

        $this->assertSame(
            ['option_m-complete' => 'selected="selected"', 'option_y-DELIVERED' => 'selected="selected"'],
            $row->getData('option_extra_attrs')
        );
    }
}
