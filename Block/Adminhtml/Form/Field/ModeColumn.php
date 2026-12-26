<?php
declare(strict_types=1);

namespace Hevard\Guard\Block\Adminhtml\Form\Field;

use Magento\Framework\View\Element\Html\Select;

/**
 * block / log / off select inside the custom rules grid.
 */
class ModeColumn extends Select
{
    public function setInputName(string $value): self
    {
        return $this->setName($value);
    }

    public function setInputId(string $value): self
    {
        return $this->setId($value);
    }

    protected function _toHtml(): string
    {
        if (!$this->getOptions()) {
            $this->setOptions([
                ['value' => 'block', 'label' => __('Block')],
                ['value' => 'log', 'label' => __('Log only')],
                ['value' => 'off', 'label' => __('Off')],
            ]);
        }
        return parent::_toHtml();
    }
}
