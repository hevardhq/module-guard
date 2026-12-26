<?php
declare(strict_types=1);

namespace Hevard\Guard\Block\Adminhtml\Form\Field;

use Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray;
use Magento\Framework\DataObject;

/**
 * Dynamic rows for custom rules.
 */
class CustomRules extends AbstractFieldArray
{
    private ?ModeColumn $modeRenderer = null;

    protected function _prepareToRender(): void
    {
        $this->addColumn('name', ['label' => __('Name')]);
        $this->addColumn('path', ['label' => __('Path prefix')]);
        $this->addColumn('ip', ['label' => __('IP / CIDR')]);
        $this->addColumn('input_key', ['label' => __('Input key')]);
        $this->addColumn('input_pattern', ['label' => __('Input pattern')]);
        $this->addColumn('mode', ['label' => __('Mode'), 'renderer' => $this->getModeRenderer()]);
        $this->_addAfter = false;
        $this->_addButtonLabel = (string)__('Add rule');
    }

    protected function _prepareArrayRow(DataObject $row): void
    {
        $options = [];
        $mode = $row->getData('mode');
        if ($mode !== null) {
            $options['option_' . $this->getModeRenderer()->calcOptionHash($mode)] = 'selected="selected"';
        }
        $row->setData('option_extra_attrs', $options);
    }

    private function getModeRenderer(): ModeColumn
    {
        if ($this->modeRenderer === null) {
            /** @var ModeColumn $renderer */
            $renderer = $this->getLayout()->createBlock(ModeColumn::class, '', ['data' => ['is_render_to_js_template' => true]]);
            $this->modeRenderer = $renderer;
        }
        return $this->modeRenderer;
    }
}
