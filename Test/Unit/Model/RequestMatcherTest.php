<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model;

use Hevard\Guard\Model\RequestData;
use Hevard\Guard\Model\RequestMatcher;
use Hevard\Guard\Model\RuleCompiler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RequestMatcherTest extends TestCase
{
    private string $backtrackLimit;

    protected function setUp(): void
    {
        $this->backtrackLimit = (string)ini_get('pcre.backtrack_limit');
    }

    protected function tearDown(): void
    {
        ini_set('pcre.backtrack_limit', $this->backtrackLimit);
    }

    private static function compiled(array $conditions): array
    {
        $compiled = (new RuleCompiler())->compile([[
            'schema' => 1, 'id' => 'r1', 'source' => 'test', 'mode' => 'block',
            'areas' => [], 'methods' => [], 'conditions' => $conditions,
        ]]);
        return $compiled['rules'][0];
    }

    private static function req(string $path = '', string $ip = '', array $keys = [], array $values = []): RequestData
    {
        return new RequestData('frontend', 'POST', $path, $ip, static function () use ($keys, $values): array {
            $set = [];
            foreach ($keys as $key) {
                $set[RequestData::normalizeKey($key)] = true;
            }
            return ['keys' => $set, 'values' => $values];
        });
    }

    private function matcher(?LoggerInterface $logger = null): RequestMatcher
    {
        return new RequestMatcher($logger ?? $this->createMock(LoggerInterface::class));
    }

    public function testPathPrefixMatchesCaseInsensitively(): void
    {
        $rule = self::compiled([['target' => 'path', 'op' => 'prefix', 'value' => 'Customer/Address_File/Upload']]);
        $this->assertTrue($this->matcher()->matches($rule, self::req('customer/address/file/upload')));
        $this->assertFalse($this->matcher()->matches($rule, self::req('customer/account/login')));
    }

    public function testPathOps(): void
    {
        $m = $this->matcher();
        $this->assertTrue($m->matches(self::compiled([['target' => 'path', 'op' => 'equals', 'value' => 'a/b']]), self::req('a/b')));
        $this->assertFalse($m->matches(self::compiled([['target' => 'path', 'op' => 'equals', 'value' => 'a/b']]), self::req('a/bc')));
        $this->assertTrue($m->matches(self::compiled([['target' => 'path', 'op' => 'contains', 'value' => 'file']]), self::req('a/file/b')));
        $this->assertTrue($m->matches(self::compiled([['target' => 'path', 'op' => 'regex', 'value' => '~^rest/[^/]+/v1/~']]), self::req('rest/default/v1/carts')));
    }

    public function testAllConditionsMustMatch(): void
    {
        $rule = self::compiled([
            ['target' => 'path', 'op' => 'prefix', 'value' => 'admin'],
            ['target' => 'ip', 'op' => 'cidr', 'value' => '10.0.0.0/8'],
        ]);
        $this->assertFalse($this->matcher()->matches($rule, self::req('admin', '203.0.113.1')));
        $this->assertTrue($this->matcher()->matches($rule, self::req('admin', '10.1.2.3')));
    }

    public function testInputKeysNormaliseCaseAndUnderscore(): void
    {
        $rule = self::compiled([['target' => 'input.keys', 'op' => 'equals', 'value' => 'sourceData']]);
        $this->assertTrue($this->matcher()->matches($rule, self::req('', '', ['source_data'])));
        $this->assertTrue($this->matcher()->matches($rule, self::req('', '', ['SOURCEDATA'])));
        $this->assertFalse($this->matcher()->matches($rule, self::req('', '', ['source'])));
    }

    public function testValueListMatchesAny(): void
    {
        $range = self::compiled([['target' => 'ip', 'op' => 'cidr', 'value' => ['10.0.0.0/8', '203.0.113.0/24']]]);
        $this->assertTrue($this->matcher()->matches($range, self::req('', '203.0.113.9')));
        $exact = self::compiled([['target' => 'ip', 'op' => 'cidr', 'value' => ['198.51.100.1', '203.0.113.9']]]);
        $this->assertTrue($this->matcher()->matches($exact, self::req('', '203.0.113.9')));
        $this->assertFalse($this->matcher()->matches($exact, self::req('', '203.0.113.10')));
    }

    public function testInputValuesRegex(): void
    {
        $rule = self::compiled([['target' => 'input.values', 'op' => 'regex', 'value' => '~\{\{\s*var\b~i']]);
        $this->assertTrue($this->matcher()->matches($rule, self::req('', '', [], ['hello', '{{ var x }}'])));
        $this->assertFalse($this->matcher()->matches($rule, self::req('', '', [], ['hello', '{ var }'])));
    }

    public function testInputValuesContainsAndEquals(): void
    {
        $contains = self::compiled([['target' => 'input.values', 'op' => 'contains', 'value' => 'EVIL']]);
        $this->assertTrue($this->matcher()->matches($contains, self::req('', '', [], ['so evil here'])));
        $equals = self::compiled([['target' => 'input.values', 'op' => 'equals', 'value' => 'exact']]);
        $this->assertTrue($this->matcher()->matches($equals, self::req('', '', [], ['EXACT'])));
        $this->assertFalse($this->matcher()->matches($equals, self::req('', '', [], ['exactly'])));
    }

    public function testLiteralPrefilterSkipsRegex(): void
    {
        ini_set('pcre.backtrack_limit', '10');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $rule = self::compiled([['target' => 'input.values', 'op' => 'regex', 'value' => '~(a+)+$~', 'literal' => '{{']]);
        $this->assertFalse($this->matcher($logger)->matches($rule, self::req('', '', [], [str_repeat('a', 5000) . 'b'])));
    }

    public function testRegexErrorFailsOpenAndLogs(): void
    {
        ini_set('pcre.backtrack_limit', '10');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with($this->anything(), $this->callback(static fn (array $c): bool => ($c['rule'] ?? null) === 'r1'));
        $rule = self::compiled([['target' => 'input.values', 'op' => 'regex', 'value' => '~(a+)+$~']]);
        $this->assertFalse($this->matcher($logger)->matches($rule, self::req('', '', [], [str_repeat('a', 5000) . 'b'])));
    }

    public function testInputLoaderNotCalledForPathOnlyRule(): void
    {
        $called = false;
        $request = new RequestData('frontend', 'GET', 'a/b', '1.2.3.4', static function () use (&$called): array {
            $called = true;
            return ['keys' => [], 'values' => []];
        });
        $rule = self::compiled([['target' => 'path', 'op' => 'prefix', 'value' => 'zzz']]);
        $this->matcher()->matches($rule, $request);
        $this->assertFalse($called);
    }

    public function testInputLoaderRunsOnce(): void
    {
        $calls = 0;
        $request = new RequestData('frontend', 'POST', '', '', static function () use (&$calls): array {
            $calls++;
            return ['keys' => ['a' => true], 'values' => ['v']];
        });
        $request->inputKeys();
        $request->inputValues();
        $request->inputKeys();
        $this->assertSame(1, $calls);
    }

    public function testLiteralGateDoesNotMatchAcrossValues(): void
    {
        $contains = self::compiled([['target' => 'input.values', 'op' => 'contains', 'value' => 'evil']]);
        $this->assertFalse($this->matcher()->matches($contains, self::req('', '', [], ['ev', 'il'])));
        $regex = self::compiled([['target' => 'input.values', 'op' => 'regex', 'value' => '~evil~i']]);
        $this->assertFalse($this->matcher()->matches($regex, self::req('', '', [], ['ev', 'il'])));
        $this->assertTrue($this->matcher()->matches($regex, self::req('', '', [], ['x', 'so EVIL'])));
    }

    public function testRequestDataPacksIpOnce(): void
    {
        $request = self::req('', '2001:DB8::1');
        $this->assertSame(inet_pton('2001:db8::1'), $request->packedIp());
        $this->assertSame('2001:db8::1', $request->canonicalIp());
        $this->assertNull(self::req('', 'nope')->packedIp());
    }

    public function testExactIpMatchIsCanonical(): void
    {
        $rule = self::compiled([['target' => 'ip', 'op' => 'cidr', 'value' => '2001:db8::1']]);
        $this->assertTrue($this->matcher()->matches($rule, self::req('', '2001:DB8:0::1')));
    }

    public function testAnchoredPatternStillMatchesALaterValue(): void
    {
        $rule = self::compiled([['target' => 'input.values', 'op' => 'regex', 'value' => '~^b$~']]);
        $this->assertTrue($this->matcher()->matches($rule, self::req('', '', [], ['a', 'b'])));
        $this->assertFalse($this->matcher()->matches($rule, self::req('', '', [], ['ab', 'cb'])));
    }

    public function testJoinedScanDoesNotMatchAcrossValues(): void
    {
        $rule = self::compiled([['target' => 'input.values', 'op' => 'regex', 'value' => '~<a[^<>]*onerror=~']]);
        $this->assertFalse($this->matcher()->matches($rule, self::req('', '', [], ['<a b', ' onerror=x'])));
        $this->assertTrue($this->matcher()->matches($rule, self::req('', '', [], ['x', '<a b onerror=x'])));
    }

    public function testAnyListedLiteralOpensTheRegexGate(): void
    {
        $rule = self::compiled([['target' => 'input.values', 'op' => 'regex', 'value' => '~x~', 'literal' => ['zzz', 'yyy']]]);
        $this->assertFalse($this->matcher()->matches($rule, self::req('', '', [], ['x'])));
        $this->assertTrue($this->matcher()->matches($rule, self::req('', '', [], ['a', 'x YYY'])));
        // the literal must sit in the value the regex matches, not just anywhere in the request
        $this->assertFalse($this->matcher()->matches($rule, self::req('', '', [], ['zzz', 'x'])));
    }
}
