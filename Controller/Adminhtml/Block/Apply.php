<?php
declare(strict_types=1);

namespace Hevard\Guard\Controller\Adminhtml\Block;

use Hevard\Guard\Model\RuleSwitch;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;

/**
 * Sets the rule behind a reported block to log only or off.
 */
class Apply extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Hevard_Guard::config';

    public function __construct(Context $context, private readonly RuleSwitch $ruleSwitch)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $rule = (string)$this->getRequest()->getParam('rule');
        $mode = (string)$this->getRequest()->getParam('mode');
        try {
            $this->ruleSwitch->apply($rule, $mode);
            $this->messageManager->addSuccessMessage(
                $mode === 'off'
                    ? __('Rule %1 is disabled.', $rule)
                    : __('Rule %1 now only logs matches. Requests it matches are allowed.', $rule)
            );
        } catch (\InvalidArgumentException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
        return $this->resultRedirectFactory->create()->setPath(
            '*/*/index',
            ['ref' => (string)$this->getRequest()->getParam('ref')]
        );
    }
}
