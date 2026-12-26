<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model;

use Hevard\Guard\Model\RuleSource\Bundled;
use Hevard\Guard\Model\RuleSource\Feed;
use Hevard\Guard\Model\RuleSwitch;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;

class RuleSwitchTest extends TestCase
{
    private array $config = [];
    private array $saved = [];
    private array $feedRules = [];
    private array $bundledRules = [
        ['id' => 'cve-a', 'title' => 'A', 'mode' => 'block', 'source' => 'bundled'],
    ];

    private function ruleSwitch(): RuleSwitch
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(fn (string $path) => $this->config[$path] ?? null);
        $writer = $this->createMock(WriterInterface::class);
        $writer->method('save')->willReturnCallback(function (string $path, $value): void {
            $this->saved[$path] = $value;
        });
        $bundled = $this->createMock(Bundled::class);
        $bundled->method('getRules')->willReturnCallback(fn () => $this->bundledRules);
        $cache = $this->createMock(TypeListInterface::class);
        $cache->method('cleanType')->with('config');
        $feed = $this->createMock(Feed::class);
        $feed->method('getRules')->willReturnCallback(fn () => $this->feedRules);
        return new RuleSwitch($scopeConfig, $writer, $cache, $bundled, $feed, new Json());
    }

    public function testDescribeBundledReflectsOverrides(): void
    {
        $this->assertSame('block', $this->ruleSwitch()->describe('cve-a')['mode']);
        $this->config['hevard_guard/rules/log_only'] = 'cve-a';
        $this->assertSame('log', $this->ruleSwitch()->describe('cve-a')['mode']);
        $this->config['hevard_guard/rules/disabled'] = 'x,cve-a';
        $this->assertSame('off', $this->ruleSwitch()->describe('cve-a')['mode']);
        $this->assertNull($this->ruleSwitch()->describe('gone'));
    }

    public function testBundledLogOnlyKeepsOtherIdsAndLeavesDisabledList(): void
    {
        $this->config['hevard_guard/rules/log_only'] = 'cve-b';
        $this->config['hevard_guard/rules/disabled'] = 'cve-a,cve-c';
        $this->ruleSwitch()->apply('cve-a', 'log');
        $this->assertSame('cve-b,cve-a', $this->saved['hevard_guard/rules/log_only']);
        $this->assertSame('cve-c', $this->saved['hevard_guard/rules/disabled']);
    }

    public function testBundledDisable(): void
    {
        $this->ruleSwitch()->apply('cve-a', 'off');
        $this->assertSame(['hevard_guard/rules/disabled' => 'cve-a'], $this->saved);
    }

    public function testCustomRuleRowModeChanges(): void
    {
        $this->config['hevard_guard/rules/custom'] = json_encode([
            '_123_4' => ['name' => 'bad bot', 'ip' => '203.0.113.0/24', 'mode' => 'block'],
            '_123_5' => ['name' => 'other', 'path' => 'x', 'mode' => 'block'],
        ]);
        $this->assertSame(
            ['id' => 'custom-_123_4', 'title' => 'bad bot', 'source' => 'custom', 'mode' => 'block'],
            $this->ruleSwitch()->describe('custom-_123_4')
        );
        $this->ruleSwitch()->apply('custom-_123_4', 'log');
        $rows = json_decode($this->saved['hevard_guard/rules/custom'], true);
        $this->assertSame('log', $rows['_123_4']['mode']);
        $this->assertSame('203.0.113.0/24', $rows['_123_4']['ip']);
        $this->assertSame('block', $rows['_123_5']['mode']);
    }

    public function testRejectsUnknownRuleAndMode(): void
    {
        try {
            $this->ruleSwitch()->apply('cve-a', 'block');
            $this->fail('mode block must be rejected');
        } catch (\InvalidArgumentException $e) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->ruleSwitch()->apply('custom-nope', 'off');
    }

    public function testDescribeFindsFeedRule(): void
    {
        $this->feedRules = [['id' => 'cve-a', 'title' => 'A2', 'mode' => 'log', 'source' => 'feed'], ['id' => 'f1', 'title' => 'F', 'source' => 'feed']];
        $this->assertSame(['id' => 'cve-a', 'title' => 'A2', 'source' => 'feed', 'mode' => 'log'], $this->ruleSwitch()->describe('cve-a'));
        $this->assertSame(['id' => 'f1', 'title' => 'F', 'source' => 'feed', 'mode' => 'block'], $this->ruleSwitch()->describe('f1'));
    }

    public function testDescribeShowsServerKillAsOff(): void
    {
        $this->feedRules = [['id' => 'cve-a', 'title' => 'A', 'mode' => 'off', 'source' => 'feed']];
        $this->config['hevard_guard/rules/log_only'] = 'cve-a';
        $this->assertSame('off', $this->ruleSwitch()->describe('cve-a')['mode']);
    }

    public function testApplyFeedRuleWritesDisabledList(): void
    {
        $this->feedRules = [['id' => 'f1', 'title' => 'F', 'mode' => 'block', 'source' => 'feed']];
        $this->ruleSwitch()->apply('f1', 'off');
        $this->assertSame(['hevard_guard/rules/disabled' => 'f1'], $this->saved);
    }

    public function testDescribeShowsHigherRevBuiltInOverFeedCopy(): void
    {
        $this->bundledRules = [['id' => 'cve-a', 'title' => 'A fixed', 'mode' => 'block', 'rev' => 2, 'source' => 'bundled']];
        $this->feedRules = [['id' => 'cve-a', 'title' => 'A', 'mode' => 'off', 'rev' => 1, 'source' => 'feed']];
        $this->assertSame(['id' => 'cve-a', 'title' => 'A fixed', 'source' => 'bundled', 'mode' => 'block'], $this->ruleSwitch()->describe('cve-a'));
    }
}
