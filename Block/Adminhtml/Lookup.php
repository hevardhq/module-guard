<?php
declare(strict_types=1);

namespace Hevard\Guard\Block\Adminhtml;

use Hevard\Guard\Model\BlockLookup;
use Hevard\Guard\Model\RuleSwitch;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

/**
 * Reference form, the block it points to, and the rule's log-only / disable buttons.
 */
class Lookup extends Template
{
    public function __construct(
        Context $context,
        private readonly BlockLookup $blockLookup,
        private readonly RuleSwitch $ruleSwitch,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getInput(): string
    {
        return trim((string)$this->getRequest()->getParam('ref'));
    }

    public function getReference(): ?string
    {
        return BlockLookup::extractReference($this->getInput());
    }

    public function getBlock(): ?array
    {
        $ref = $this->getReference();
        return $ref === null ? null : $this->blockLookup->find($ref);
    }

    public function getRule(string $id): ?array
    {
        return $this->ruleSwitch->describe($id);
    }

    public function getConfigUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => 'hevard_guard']);
    }
}
