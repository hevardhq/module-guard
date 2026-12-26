<?php
declare(strict_types=1);

namespace Hevard\Guard\Controller\Adminhtml\Block;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

/**
 * Look up a 403 reference: which rule blocked the request.
 */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Hevard_Guard::config';

    public function execute()
    {
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('Hevard_Guard::block_lookup');
        $page->getConfig()->getTitle()->prepend(__('Hevard Guard Block Lookup'));
        return $page;
    }
}
