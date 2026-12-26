<?php
declare(strict_types=1);

namespace Hevard\Guard\Model\RuleSource;

use Hevard\Guard\Api\RuleSourceInterface;
use Hevard\Guard\Model\Feed\State;
use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Rules from the last installed feed bundle.
 */
class Feed implements RuleSourceInterface
{
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly State $state
    ) {
    }

    public function getCacheKey(): string
    {
        return (string)$this->scopeConfig->getValue(State::XML_PATH_INSTALLED);
    }

    public function getRules(): array
    {
        $rules = [];
        foreach ($this->state->bundle()['rules'] as $rule) {
            $rules[] = ['source' => 'feed'] + $rule;
        }
        return $rules;
    }
}
