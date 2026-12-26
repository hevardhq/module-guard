<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model\Feed;

use Hevard\Guard\Model\Feed\State;
use Hevard\Guard\Model\Feed\Status;
use Hevard\Guard\Model\RuleProvider;
use Hevard\Guard\Model\RuleSource\Bundled;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StatusTest extends TestCase
{
    private array $config = [
        'hevard_guard/general/enabled' => '1',
    ];
    private array $activeRules = [['id' => 'a'], ['id' => 'b']];

    private function summary(array $state, array $bundle = ['version' => null, 'sha256' => null, 'rules' => []]): array
    {
        $stateModel = $this->createMock(State::class);
        $stateModel->method('load')->willReturn($state + [
            'last_check' => null, 'last_error' => null, 'license' => null,
            'messages' => [], 'dismissed' => [], 'changed_overrides' => [],
        ]);
        $stateModel->method('bundle')->willReturn($bundle);
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(fn (string $path) => $this->config[$path] ?? null);
        $scopeConfig->method('isSetFlag')->willReturnCallback(fn (string $path) => (bool)($this->config[$path] ?? false));
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('date')->willReturnCallback(static fn ($ts) => new \DateTime('@' . $ts));
        $bundled = $this->createMock(Bundled::class);
        $bundled->method('getVersion')->willReturn('2026.12.15');
        $rules = $this->createMock(RuleProvider::class);
        $rules->method('getActiveRules')->willReturnCallback(fn () => $this->activeRules);
        return (new Status($stateModel, $scopeConfig, $timezone, $bundled, $rules))->summary();
    }

    /**
     * @dataProvider licenses
     */
    #[DataProvider('licenses')]
    public function testPlanAndLicenseTexts(?array $license, string $plan, ?string $text): void
    {
        $summary = $this->summary(['license' => $license]);
        $this->assertSame($plan, $summary['plan']);
        $this->assertSame($text, $summary['license']);
    }

    public static function licenses(): array
    {
        $r = static fn (string $status, ?string $to = null, ?string $expires = null, ?string $plan = null) =>
            ['status' => $status, 'licensed_to' => $to, 'expires_at' => $expires, 'manage_url' => null, 'plan' => $plan];
        return [
            'never checked' => [null, 'Free', null],
            'none' => [$r('none'), 'Free', null],
            'valid' => [$r('valid', 'Example Ltd'), 'Plus', 'Licensed to Example Ltd'],
            'valid named plan' => [$r('valid', null, '2027-12-19T00:00:00Z', 'Pro'), 'Pro', 'Licensed until 2027-12-19'],
            'invalid' => [$r('invalid'), 'Free', 'License key not recognised. Check it on your Hevard account.'],
            'expired' => [$r('expired', null, '2026-11-30T00:00:00Z', 'Pro'), 'Free', 'License expired on 2026-11-30.'],
            'expired no date' => [$r('expired'), 'Free', 'License expired.'],
            'revoked' => [$r('revoked'), 'Free', 'License key revoked.'],
            'domain not listed' => [$r('domain_not_listed'), 'Free', 'This store\'s domain is not on your license. Add it on your Hevard account, then click Check now.'],
            'unknown' => [$r('paused'), 'Free', 'License status: paused'],
        ];
    }

    public function testProtection(): void
    {
        $summary = $this->summary([]);
        $this->assertSame([true, 2], [$summary['protected'], $summary['active_rules']]);
        $this->config['hevard_guard/general/enabled'] = '0';
        $this->assertFalse($this->summary([])['protected']);
        $this->config['hevard_guard/general/enabled'] = '1';
        $this->activeRules = [];
        $this->assertFalse($this->summary([])['protected']);
    }

    public function testRulesLine(): void
    {
        $this->assertSame('Built-in 2026.12.15 · no update installed', $this->summary([])['rules']);
        $this->assertSame(
            'Built-in 2026.12.15 · update v1',
            $this->summary([], ['version' => 'v1', 'sha256' => 'a', 'rules' => []])['rules']
        );
    }

    public function testNoUpdatesOffNote(): void
    {
        $this->assertArrayNotHasKey('updates_off_note', $this->summary([], ['version' => 'v1', 'sha256' => 'a', 'rules' => []]));
    }

    public function testEnabledFollowsModuleSwitch(): void
    {
        $this->assertTrue($this->summary([])['enabled']);
        $this->config['hevard_guard/general/enabled'] = '0';
        $this->assertFalse($this->summary([])['enabled']);
    }

    public function testDismissedMessagesHidden(): void
    {
        $summary = $this->summary([
            'messages' => [['id' => 'm1', 'level' => 'info', 'text' => 'a', 'url' => null], ['id' => 'm2', 'level' => 'info', 'text' => 'b', 'url' => null]],
            'dismissed' => ['m1'],
        ]);
        $this->assertSame(['m2'], array_column($summary['messages'], 'id'));
    }

    public function testTimesAndError(): void
    {
        $summary = $this->summary(['last_check' => 0, 'last_error' => 'boom', 'changed_overrides' => ['x']]);
        $this->assertSame(['1970-01-01 00:00', 'boom', ['x']], [$summary['last_check'], $summary['last_error'], $summary['changed_overrides']]);
        $this->assertArrayNotHasKey('next_check', $summary);
    }
}
