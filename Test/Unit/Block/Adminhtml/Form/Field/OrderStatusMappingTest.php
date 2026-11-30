<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Block\Adminhtml\Form\Field\MagentoOrderStatusColumn;
use Yespo\Cdp\Block\Adminhtml\Form\Field\YespoOrderStatusColumn;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\Source\MagentoOrderStatus;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\DataObject;
use Magento\Framework\Escaper;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\UrlInterface;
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
        $escaper->method('escapeHtmlAttr')->willReturnArgument(0);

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
        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnCallback(static fn (string $route): string => '/admin/' . $route);
        $context->method('getUrlBuilder')->willReturn($urlBuilder);

        $this->config = $this->createMock(Config::class);
        $magentoSource = $this->createMock(MagentoOrderStatus::class);
        $magentoSource->method('toOptionArray')->willReturn([
            ['value' => 'pending', 'label' => 'Pending'],
            ['value' => 'custom', 'label' => 'Custom'],
        ]);
        $this->block = new TestableOrderStatusMapping(
            $context,
            $this->config,
            $magentoSource,
            new Json()
        );
    }

    /**
     * @param array<mixed> $saved
     * @return AbstractElement&MockObject
     */
    private function makeElement(array $saved = []): AbstractElement&MockObject
    {
        $element = $this->getMockBuilder(AbstractElement::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $element->setData('value', $saved);
        return $element;
    }

    /**
     * @return void
     */
    public function testEveryMagentoStatusGetsARowFromTheEffectiveMapping(): void
    {
        $this->config->method('getOrderStatusMapping')->willReturn(['pending' => 'INITIALIZED']);
        $element = $this->makeElement();

        $html = $this->block->renderElement($element);

        $rows = $element->getData('value');
        $this->assertSame(['pending', 'custom'], array_keys($rows));
        $this->assertSame('INITIALIZED', $rows['pending']['yespo_status']);
        $this->assertSame('', $rows['custom']['yespo_status']);
        $this->assertSame(0, $rows['pending']['yespo_locked']);
        $this->assertStringContainsString($this->block->stubHtml, $html);
        $this->assertStringContainsString(
            'Map your store’s order statuses to Yespo statuses so order data syncs automatically.',
            $html
        );
        $this->assertStringNotContainsString('Saved mappings can’t be changed', $html);
    }

    /**
     * @return void
     */
    public function testTheScriptReceivesTheSavedMapping(): void
    {
        $this->config->method('getOrderStatusMapping')->willReturn(['pending' => 'INITIALIZED']);

        $html = $this->block->renderElement($this->makeElement());

        $this->assertStringContainsString('order-status-mapping', $html);
        $this->assertStringContainsString('"saved":{"pending":"INITIALIZED","custom":""}', $html);
        $this->assertStringContainsString('saveOrderStatusMapping', $html);
    }

    public function testMappedRowsAreLockedOnceSyncStartedButUnmappedStayEditable(): void
    {
        $this->config->method('isDataSyncLockedRaw')->willReturn(true);
        $this->config->method('getOrderStatusMapping')->willReturn(['pending' => 'INITIALIZED']);
        $element = $this->makeElement();

        $html = $this->block->renderElement($element);

        $rows = $element->getData('value');
        $this->assertSame(1, $rows['pending']['yespo_locked']);
        $this->assertSame(0, $rows['custom']['yespo_locked']);
        $this->assertStringContainsString(
            'Saved mappings can’t be changed after synchronization starts. '
            . 'To change them, disconnect and reconnect the integration.',
            $html
        );
    }

    /**
     * @return void
     */
    public function testGridHasAMagentoAndAYespoStatusColumn(): void
    {
        $this->block->prepareToRender();

        $columns = $this->block->getColumns();
        $this->assertSame(['magento_status', 'yespo_status'], array_keys($columns));
        $this->assertSame('Magento statuses', (string) $columns['magento_status']['label']);
        $this->assertSame('Yespo statuses', (string) $columns['yespo_status']['label']);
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
