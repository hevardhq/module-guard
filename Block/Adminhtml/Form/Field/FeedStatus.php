<?php
declare(strict_types=1);

namespace Hevard\Guard\Block\Adminhtml\Form\Field;

use Hevard\Guard\Model\Feed\Status;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Overview at the top of the settings page (protection, plan, rules, last check), with Check now / Dismiss / Mark as reviewed links.
 */
class FeedStatus extends Field
{
    protected $_template = 'Hevard_Guard::feed_status.phtml';

    public function __construct(
        Context $context,
        private readonly Status $status,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getSummary(): array
    {
        return $this->status->summary();
    }

    public function getCheckUrl(): string
    {
        return $this->getUrl('hevardguard/feed/check');
    }

    public function getDismissUrl(string $messageId): string
    {
        return $this->getUrl('hevardguard/feed/dismiss', ['message' => $messageId]);
    }

    public function getReviewedUrl(): string
    {
        return $this->getUrl('hevardguard/feed/dismiss', ['reviewed' => 1]);
    }

    /**
     * Full-width row: the overview has its own labels.
     */
    public function render(AbstractElement $element): string
    {
        return $this->_decorateRowHtml($element, '<td colspan="4">' . $this->_toHtml() . '</td>');
    }
}
