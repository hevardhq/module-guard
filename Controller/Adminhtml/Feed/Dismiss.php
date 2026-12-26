<?php
declare(strict_types=1);

namespace Hevard\Guard\Controller\Adminhtml\Feed;

use Hevard\Guard\Model\Feed\State;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;

/**
 * Dismiss a server message (?message=<id>) or mark "updated since you changed them" as reviewed (?reviewed=1).
 */
class Dismiss extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Hevard_Guard::config';
    private const MAX_DISMISSED = 50;

    public function __construct(Context $context, private readonly State $state)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $state = $this->state->load();
        $messageId = (string)$this->getRequest()->getParam('message');
        if ($messageId !== '') {
            $dismissed = array_values(array_unique([...(array)$state['dismissed'], $messageId]));
            $state['dismissed'] = array_slice($dismissed, -self::MAX_DISMISSED);
        } elseif ($this->getRequest()->getParam('reviewed')) {
            $state['changed_overrides'] = [];
        }
        $this->state->save($state);
        return $this->resultRedirectFactory->create()->setPath('adminhtml/system_config/edit', ['section' => 'hevard_guard']);
    }
}
