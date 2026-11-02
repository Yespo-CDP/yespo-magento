<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Model\Config;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;

/**
 * Maps Magento order statuses to Yespo order statuses.
 */
class OrderStatusMapping extends AbstractFieldArray
{
    private ?MagentoOrderStatusColumn $magentoStatusRenderer = null;
    private ?YespoOrderStatusColumn $yespoStatusRenderer = null;

    /**
     * @param Context $context
     * @param Config $config
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return void
     * @throws LocalizedException
     */
    protected function _prepareToRender(): void
    {
        $this->addColumn('magento_status', [
            'label'    => __('Magento Order Status'),
            'renderer' => $this->getMagentoStatusRenderer(),
        ]);
        $this->addColumn('yespo_status', [
            'label'    => __('Yespo Order Status'),
            'renderer' => $this->getYespoStatusRenderer(),
            'style'    => 'width:220px',
        ]);
        $this->_addAfter       = false;
        $this->_addButtonLabel = (string) __('Add Mapping');
    }

    /**
     * @param DataObject $row
     * @return void
     * @throws LocalizedException
     */
    protected function _prepareArrayRow(DataObject $row): void
    {
        $magentoRenderer = $this->getMagentoStatusRenderer();
        $yespoRenderer    = $this->getYespoStatusRenderer();

        $magentoKey = 'option_' . $magentoRenderer->calcOptionHash($row->getData('magento_status'));
        $yespoKey   = 'option_' . $yespoRenderer->calcOptionHash($row->getData('yespo_status'));

        $row->setData('option_extra_attrs', [
            $magentoKey => 'selected="selected"',
            $yespoKey   => 'selected="selected"',
        ]);
    }

    /**
     * @param AbstractElement $element
     * @return string
     */
    protected function _getElementHtml(AbstractElement $element): string
    {
        if (!$this->config->isDataSyncEnabledRaw() && !$this->config->wasDataSyncEverStartedRaw()) {
            return parent::_getElementHtml($element);
        }

        $element->setData('disabled', true);
        /** @var string $message Escaper::escapeHtml() returns a string for a string input */
        $message = $this->_escaper->escapeHtml(
            (string) __(
                'Locked because the historical import has been started. Reconnect the integration '
                . 'from scratch to change the mapping.'
            )
        );
        $note = '<p class="note" style="margin-top:8px">' . $message . '</p>';

        return parent::_getElementHtml($element) . $note;
    }

    /**
     * @return MagentoOrderStatusColumn
     * @throws LocalizedException
     */
    private function getMagentoStatusRenderer(): MagentoOrderStatusColumn
    {
        if ($this->magentoStatusRenderer === null) {
            /** @var MagentoOrderStatusColumn $block */
            $block = $this->getLayout()->createBlock(
                MagentoOrderStatusColumn::class,
                '',
                ['data' => ['is_render_to_js_template' => true]]
            );
            $this->magentoStatusRenderer = $block;
        }
        return $this->magentoStatusRenderer;
    }

    /**
     * @return YespoOrderStatusColumn
     * @throws LocalizedException
     */
    private function getYespoStatusRenderer(): YespoOrderStatusColumn
    {
        if ($this->yespoStatusRenderer === null) {
            /** @var YespoOrderStatusColumn $block */
            $block = $this->getLayout()->createBlock(
                YespoOrderStatusColumn::class,
                '',
                ['data' => ['is_render_to_js_template' => true]]
            );
            $this->yespoStatusRenderer = $block;
        }
        return $this->yespoStatusRenderer;
    }
}
