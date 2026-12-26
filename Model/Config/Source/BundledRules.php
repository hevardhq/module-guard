<?php
declare(strict_types=1);

namespace Hevard\Guard\Model\Config\Source;

use Hevard\Guard\Model\RuleSource\Bundled;
use Hevard\Guard\Model\RuleSource\Feed;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Built-in and update rules for the "log only" and "disabled" multiselects (an update copy replaces a built-in rule).
 */
class BundledRules implements OptionSourceInterface
{
    public function __construct(
        private readonly Bundled $bundled,
        private readonly Feed $feed
    ) {
    }

    public function toOptionArray(): array
    {
        $options = [];
        foreach ([$this->bundled->getRules(), $this->feed->getRules()] as $i => $rules) {
            foreach ($rules as $rule) {
                $options[$rule['id']] = [
                    'value' => $rule['id'],
                    'label' => sprintf('%s — %s', $rule['id'], $rule['title'] ?? '') . ($i === 1 ? ' (update)' : ''),
                ];
            }
        }
        return array_values($options);
    }
}
