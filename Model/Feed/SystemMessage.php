<?php
declare(strict_types=1);

namespace Hevard\Guard\Model\Feed;

use Magento\Framework\Escaper;
use Magento\Framework\Notification\MessageInterface;

/**
 * A critical server message in the admin system message bar until dismissed on the Hevard Guard settings page.
 */
class SystemMessage implements MessageInterface
{
    private ?array $message = null;
    private bool $loaded = false;

    public function __construct(
        private readonly State $state,
        private readonly Escaper $escaper
    ) {
    }

    public function getIdentity(): string
    {
        return 'hevard_guard_feed_' . ($this->current()['id'] ?? '');
    }

    public function isDisplayed(): bool
    {
        return $this->current() !== null;
    }

    public function getText(): string
    {
        $message = $this->current() ?? ['text' => '', 'url' => null];
        $text = 'Hevard Guard: ' . $this->escaper->escapeHtml($message['text']);
        // The Updater keeps only https URLs; escaping for the attribute is enough here.
        if ($message['url']) {
            $text .= sprintf(' <a href="%s" target="_blank" rel="noopener">%s</a>', $this->escaper->escapeHtml($message['url']), 'More information');
        }
        return $text . ' Dismiss it under Stores › Configuration › Security › Hevard Guard.';
    }

    public function getSeverity(): int
    {
        return self::SEVERITY_CRITICAL;
    }

    private function current(): ?array
    {
        if (!$this->loaded) {
            $this->loaded = true;
            $state = $this->state->load();
            $dismissed = array_flip((array)$state['dismissed']);
            foreach ((array)$state['messages'] as $message) {
                if (($message['level'] ?? '') === 'critical' && !isset($dismissed[$message['id']])) {
                    $this->message = $message;
                    break;
                }
            }
        }
        return $this->message;
    }
}
