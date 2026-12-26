<?php
declare(strict_types=1);

namespace Hevard\Guard\Model\Feed;

use Hevard\Guard\Model\RuleProvider;
use Hevard\Guard\Model\RuleSource\Bundled;
use Hevard\Guard\Plugin\RequestFilter;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

/**
 * What the settings page overview and the CLI show: protection, plan, license, rules and the last check.
 */
class Status
{
    public function __construct(
        private readonly State $state,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly TimezoneInterface $timezone,
        private readonly Bundled $bundled,
        private readonly RuleProvider $ruleProvider
    ) {
    }

    public function summary(): array
    {
        $state = $this->state->load();
        $bundle = $this->state->bundle();
        $enabled = $this->scopeConfig->isSetFlag(RequestFilter::XML_PATH_ENABLED);
        $license = is_array($state['license']) ? $state['license'] : ['status' => 'none'];
        $status = (string)$license['status'];
        $dismissed = array_flip((array)$state['dismissed']);
        $activeRules = count($this->ruleProvider->getActiveRules());
        $plan = $license['plan'] ?? null;

        return [
            'protected' => $enabled && $activeRules > 0,
            'active_rules' => $activeRules,
            // The server names the plan, so new tiers need no module upgrade.
            'plan' => $status !== 'valid' ? 'Free' : (is_string($plan) && $plan !== '' ? $plan : 'Plus'),
            'enabled' => $enabled,
            'license' => self::licenseText($license),
            'manage_url' => $license['manage_url'] ?? null,
            'rules' => sprintf('Built-in %s · ', $this->bundled->getVersion())
                . ($bundle['version'] !== null ? 'update ' . $bundle['version'] : 'no update installed'),
            'last_check' => $this->time($state['last_check']),
            'last_error' => $state['last_error'],
            'changed_overrides' => array_values((array)$state['changed_overrides']),
            'messages' => array_values(array_filter(
                (array)$state['messages'],
                static fn (array $m): bool => !isset($dismissed[$m['id']])
            )),
        ];
    }

    /**
     * API §2.4 texts; null when no key was sent (the plan line already says Free).
     */
    private static function licenseText(array $license): ?string
    {
        $date = static fn (?string $iso): string => substr((string)$iso, 0, 10);
        $to = $license['licensed_to'] ?? null;
        $expires = $license['expires_at'] ?? null;
        return match ($license['status']) {
            'none' => null,
            'valid' => ($to !== null ? 'Licensed to ' . $to : 'Licensed') . ($expires !== null ? ' until ' . $date($expires) : ''),
            'invalid' => 'License key not recognised. Check it on your Hevard account.',
            'expired' => $expires !== null ? 'License expired on ' . $date($expires) . '.' : 'License expired.',
            'revoked' => 'License key revoked.',
            'domain_not_listed' => 'This store\'s domain is not on your license. Add it on your Hevard account, then click Check now.',
            default => 'License status: ' . $license['status'],
        };
    }

    private function time(mixed $timestamp): ?string
    {
        return $timestamp === null ? null : $this->timezone->date((int)$timestamp)->format('Y-m-d H:i');
    }
}
