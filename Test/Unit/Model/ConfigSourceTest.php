<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model;

use Hevard\Guard\Model\RuleSource\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;

class ConfigSourceTest extends TestCase
{
    private function source(mixed $value): Config
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([['hevard_guard/rules/custom', 'default', null, $value]]);
        return new Config($scopeConfig, new Json());
    }

    public function testRowBecomesRule(): void
    {
        $rules = $this->source(json_encode(['_row1' => [
            'name' => 'Block upload', 'path' => '/Customer/Address_File/Upload/', 'ip' => '10.0.0.0/8, 203.0.113.7',
            'input_key' => 'foo,bar_baz', 'input_pattern' => 'evil', 'mode' => 'block',
        ]]))->getRules();

        $this->assertCount(1, $rules);
        $rule = $rules[0];
        $this->assertSame('custom-_row1', $rule['id']);
        $this->assertSame('Block upload', $rule['title']);
        $this->assertSame('custom', $rule['source']);
        $this->assertSame(1, $rule['schema']);
        $this->assertSame([], $rule['areas']);
        $this->assertSame([], $rule['methods']);
        $this->assertSame('block', $rule['mode']);
        $this->assertSame([
            ['target' => 'path', 'op' => 'prefix', 'value' => 'customer/address/file/upload'],
            ['target' => 'ip', 'op' => 'cidr', 'value' => ['10.0.0.0/8', '203.0.113.7']],
            ['target' => 'input.keys', 'op' => 'equals', 'value' => ['foo', 'bar_baz']],
            ['target' => 'input.values', 'op' => 'regex', 'value' => '~evil~i'],
        ], $rule['conditions']);
    }

    public function testPatternWithTildeIsEscaped(): void
    {
        $rules = $this->source(json_encode(['r' => ['input_pattern' => 'a~b', 'mode' => 'log']]))->getRules();
        $this->assertSame('~a\~b~i', $rules[0]['conditions'][0]['value']);
        $this->assertSame('log', $rules[0]['mode']);
    }

    public function testModeDefaultsToBlock(): void
    {
        $rules = $this->source(json_encode(['r' => ['path' => 'x']]))->getRules();
        $this->assertSame('block', $rules[0]['mode']);
    }

    public function testEmptyRowIsSkipped(): void
    {
        $rules = $this->source(json_encode(['r' => ['name' => 'nothing', 'mode' => 'block', 'path' => '  ', 'ip' => '']]))->getRules();
        $this->assertSame([], $rules);
    }

    public function testEmptyOrMissingConfigReturnsNoRules(): void
    {
        $this->assertSame([], $this->source(null)->getRules());
        $this->assertSame([], $this->source('')->getRules());
        $this->assertSame([], $this->source('not json')->getRules());
    }

    public function testCacheKeyIsRawConfig(): void
    {
        $this->assertSame('{"a":1}', $this->source('{"a":1}')->getCacheKey());
        $this->assertSame('', $this->source(null)->getCacheKey());
    }
}
