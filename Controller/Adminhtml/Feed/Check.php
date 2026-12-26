<?php
declare(strict_types=1);

namespace Hevard\Guard\Controller\Adminhtml\Feed;

use Hevard\Guard\Model\Feed\Result;
use Hevard\Guard\Model\Feed\Updater;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;

/**
 * "Check now" on the settings page. A link (a form can't nest in the config form); the admin secret URL key guards it.
 */
class Check extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Hevard_Guard::config';

    public function __construct(Context $context, private readonly Updater $updater)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $result = $this->updater->run();
        match ($result->status) {
            Result::OK => $this->messageManager->addSuccessMessage($result->message),
            Result::ERROR => $this->messageManager->addErrorMessage($result->message),
            default => $this->messageManager->addNoticeMessage($result->message),
        };
        return $this->resultRedirectFactory->create()->setPath('adminhtml/system_config/edit', ['section' => 'hevard_guard']);
    }
}
