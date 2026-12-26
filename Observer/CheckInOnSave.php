<?php
declare(strict_types=1);

namespace Hevard\Guard\Observer;

use Hevard\Guard\Model\Feed\Result;
use Hevard\Guard\Model\Feed\State;
use Hevard\Guard\Model\Feed\Updater;
use Hevard\Guard\Plugin\RequestFilter;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;

/**
 * Checks in right after the settings are saved with a different key or with the module turned on.
 * Runs on the section-changed event, after Magento reloads config, so the new key is read. The key is compared with
 * the one last sent, because Magento lists an obscure field as changed on every save once it holds a value.
 */
class CheckInOnSave implements ObserverInterface
{
    public function __construct(
        private readonly Updater $updater,
        private readonly ManagerInterface $messageManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly State $state
    ) {
    }

    public function execute(Observer $observer): void
    {
        if (!$this->scopeConfig->isSetFlag(RequestFilter::XML_PATH_ENABLED)) {
            return;
        }
        try {
            $sent = $this->state->load()['key_hash'] ?? hash('sha256', '');
            $keyChanged = hash('sha256', (string)$this->updater->licenseKey()) !== $sent;
            $turnedOn = in_array(RequestFilter::XML_PATH_ENABLED, (array)$observer->getEvent()->getData('changed_paths'), true);
            if (!$keyChanged && !$turnedOn) {
                return;
            }
            $result = $this->updater->run();
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(__('Hevard Guard could not check for updates: %1', $e->getMessage()));
            return;
        }
        match ($result->status) {
            Result::OK => $this->messageManager->addSuccessMessage($result->message),
            Result::ERROR => $this->messageManager->addErrorMessage($result->message),
            default => $this->messageManager->addNoticeMessage($result->message),
        };
    }
}
