<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\Source\MagentoOrderStatus;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;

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
     * @param MagentoOrderStatus $magentoOrderStatus
     * @param Json $json
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly MagentoOrderStatus $magentoOrderStatus,
        private readonly Json $json,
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
            'label'    => __('Magento statuses'),
            'renderer' => $this->getMagentoStatusRenderer(),
        ]);
        $this->addColumn('yespo_status', [
            'label'    => __('Yespo statuses'),
            'renderer' => $this->getYespoStatusRenderer(),
            'style'    => 'width:220px',
        ]);
        $this->_addAfter = false;
    }

    /**
     * @param DataObject $row
     * @return void
     * @throws LocalizedException
     */
    protected function _prepareArrayRow(DataObject $row): void
    {
        $magentoKey = 'option_' . $this->getMagentoStatusRenderer()->calcOptionHash($row->getData('magento_status'));
        $yespoKey   = 'option_' . $this->getYespoStatusRenderer()->calcOptionHash($row->getData('yespo_status'));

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
        $locked  = $this->config->isDataSyncLockedRaw();
        $mapping = $this->config->getOrderStatusMapping();

        $rows  = [];
        $saved = [];
        foreach ($this->magentoOrderStatus->toOptionArray() as $option) {
            $code  = $option['value'];
            $yespo = $mapping[$code] ?? '';
            $saved[$code] = $yespo;
            $rows[$code]  = [
                'magento_status' => $code,
                'magento_label'  => $option['label'],
                'yespo_status'   => $yespo,
                'yespo_locked'   => $locked && $yespo !== '' ? 1 : 0,
            ];
        }
        $element->setData('value', $rows);

        $description = $locked
            ? __('Saved mappings can’t be changed after synchronization starts. To change them, disconnect and reconnect the integration.')
            : __('Map your store’s order statuses to Yespo statuses so order data syncs automatically.');
        $gridId = (string) $element->getId();
        $init = [
            '#grid_' . $gridId => [
                'Yespo_Cdp/js/order-status-mapping' => [
                    'saved'   => (object) $saved,
                    'saveUrl' => $this->getUrl('yespo/setup/saveOrderStatusMapping'),
                ],
            ],
        ];

        return '<p class="note yespo-status-mapping__description">'
            . $this->escapeHtml((string) $description) . '</p>'
            . '<div id="grid_' . $this->escapeHtmlAttr($gridId) . '" class="yespo-status-mapping">'
            . parent::_getElementHtml($element) . '</div>'
            . '<script type="text/x-magento-init">' . $this->json->serialize($init) . '</script>';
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
