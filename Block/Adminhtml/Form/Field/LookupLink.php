<?php
declare(strict_types=1);

namespace Hevard\Guard\Block\Adminhtml\Form\Field;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Link from the config page to the block lookup (built with getUrl so it carries the admin secret key).
 */
class LookupLink extends Field
{
    protected function _getElementHtml(AbstractElement $element): string
    {
        return sprintf(
            '<a href="%s" class="action-secondary" style="display:inline-block;text-decoration:none">%s</a>',
            $this->escapeUrl($this->getUrl('hevardguard/block/index')),
            $this->escapeHtml(__('Open the Forbidden code lookup'))
        );
    }
}
