<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model;

use Hevard\Guard\Model\RuleCompiler;
use PHPUnit\Framework\TestCase;

class RuleCompilerTest extends TestCase
{
    private RuleCompiler $compiler;

    protected function setUp(): void
    {
        $this->compiler = new RuleCompiler();
    }

    private static function rule(string $id, array $conditions, array $areas = [], array $methods = []): array
    {
        return [
            'schema' => 1, 'id' => $id, 'source' => 'test', 'mode' => 'block',
            'areas' => $areas, 'methods' => $methods, 'conditions' => $conditions,
        ];
    }

    private static function pathCond(string $value = 'x'): array
    {
        return ['target' => 'path', 'op' => 'prefix', 'value' => $value];
    }

    private static function ids(array $selected): array
    {
        return array_column($selected['rules'], 'id');
    }

    public function testSelectByAreaAndMethod(): void
    {
        $compiled = $this->compiler->compile([
            self::rule('A', [self::pathCond()], ['frontend'], ['POST']),
            self::rule('B', [self::pathCond()]),
        ]);
        $this->assertSame(['A', 'B'], self::ids($this->compiler->select($compiled, 'frontend', 'POST')));
        $this->assertSame(['B'], self::ids($this->compiler->select($compiled, 'graphql', 'POST')));
        $this->assertSame(['B'], self::ids($this->compiler->select($compiled, 'frontend', 'GET')));
    }

    public function testUnknownAreaOrMethodFallsBackToScan(): void
    {
        $compiled = $this->compiler->compile([
            self::rule('A', [self::pathCond()], ['frontend'], ['POST']),
            self::rule('B', [self::pathCond()]),
        ]);
        $this->assertSame(['B'], self::ids($this->compiler->select($compiled, 'crontab', 'POST')));
        $this->assertSame(['B'], self::ids($this->compiler->select($compiled, 'frontend', 'PROPFIND')));
    }

    public function testMethodIsCaseInsensitive(): void
    {
        $compiled = $this->compiler->compile([self::rule('A', [self::pathCond()], [], ['post'])]);
        $this->assertSame(['A'], self::ids($this->compiler->select($compiled, 'frontend', 'POST')));
        $this->assertSame(['A'], self::ids($this->compiler->select($compiled, 'frontend', 'post')));
    }

    public function testInputFlag(): void
    {
        $compiled = $this->compiler->compile([
            self::rule('P', [self::pathCond(), ['target' => 'ip', 'op' => 'cidr', 'value' => '1.2.3.4']], ['frontend']),
            self::rule('K', [['target' => 'input.keys', 'op' => 'equals', 'value' => 'a']], ['graphql']),
        ]);
        $this->assertFalse($this->compiler->select($compiled, 'frontend', 'GET')['input']);
        $this->assertTrue($this->compiler->select($compiled, 'graphql', 'POST')['input']);
        $this->assertFalse($this->compiler->select($compiled, 'adminhtml', 'POST')['input']);
    }

    public function testNormalisesValues(): void
    {
        $compiled = $this->compiler->compile([self::rule('N', [
            ['target' => 'input.values', 'op' => 'regex', 'value' => '~x~', 'literal' => 'AB{{'],
            ['target' => 'input.keys', 'op' => 'equals', 'value' => 'source_Data'],
            ['target' => 'ip', 'op' => 'cidr', 'value' => ['1.2.3.4', '10.0.0.0/8']],
            self::pathCond('Customer/Address_File/Upload'),
        ])]);
        $conditions = $compiled['rules'][0]['conditions'];
        // compiler orders conditions cheapest first: path, ip, input.keys, input.values
        $this->assertSame(['path', 'ip', 'input.keys', 'input.values'], array_column($conditions, 'target'));
        $this->assertSame(['customer/address/file/upload'], $conditions[0]['values']);
        $this->assertSame(['1.2.3.4' => true], $conditions[1]['exact']);
        $this->assertCount(1, $conditions[1]['cidr']);
        $this->assertSame(['sourcedata' => true], $conditions[2]['set']);
        $this->assertSame(['ab{{'], $conditions[3]['literals']);
        $this->assertSame(['~x~'], $conditions[3]['patterns']);
    }

    public function testInvalidRulesAreDropped(): void
    {
        $compiled = $this->compiler->compile([
            self::rule('empty', []),
            self::rule('badtarget', [['target' => 'cookie', 'op' => 'equals', 'value' => 'a']]),
            self::rule('badop', [['target' => 'path', 'op' => 'soundex', 'value' => 'a']]),
            self::rule('badregex', [['target' => 'input.values', 'op' => 'regex', 'value' => '(unclosed']]),
            self::rule('badcidr', [['target' => 'ip', 'op' => 'cidr', 'value' => '10.0.0.0/33']]),
            self::rule('emptyvalue', [['target' => 'path', 'op' => 'prefix', 'value' => '']]),
            self::rule('keyop', [['target' => 'input.keys', 'op' => 'regex', 'value' => '~a~']]),
            self::rule('ok', [self::pathCond()]),
        ]);
        $this->assertSame(['ok'], array_column($compiled['rules'], 'id'));
        $this->assertSame(
            ['empty', 'badtarget', 'badop', 'badregex', 'badcidr', 'emptyvalue', 'keyop'],
            $compiled['dropped']
        );
    }

    public function testCompiledOutputIsPlainData(): void
    {
        $compiled = $this->compiler->compile([
            self::rule('A', [self::pathCond(), ['target' => 'ip', 'op' => 'cidr', 'value' => '2001:db8::/32']], ['frontend']),
        ]);
        $roundTrip = eval('return ' . var_export($compiled, true) . ';');
        $this->assertSame($compiled, $roundTrip);
    }

    public function testDerivesLiteralFromPlainPattern(): void
    {
        $literal = function (string $pattern, ?string $explicit = null): ?string {
            $condition = ['target' => 'input.values', 'op' => 'regex', 'value' => $pattern];
            if ($explicit !== null) {
                $condition['literal'] = $explicit;
            }
            $compiled = $this->compiler->compile([self::rule('L', [$condition])]);
            return $compiled['rules'][0]['conditions'][0]['literals'][0] ?? null;
        };
        $this->assertSame('evil', $literal('~Evil~i'));
        $this->assertSame('a~b', $literal('~a\~b~i'));
        $this->assertSame('evil-pattern-1', $literal('~evil-pattern-1~i'));
        $this->assertNull($literal('~ev(il|ul)~i'));
        $this->assertNull($literal('~^admin$~'));
        $this->assertNull($literal('~a.b~'));
        $this->assertSame('{{', $literal('~\{\{\s*var~i', '{{'));
    }

    public function testStringOpsCarryLiteralsForTheGate(): void
    {
        $compiled = $this->compiler->compile([self::rule('S', [
            ['target' => 'input.values', 'op' => 'contains', 'value' => ['EVIL', 'bad']],
        ])]);
        $this->assertSame(['evil', 'bad'], $compiled['rules'][0]['conditions'][0]['values']);
    }

    public function testPathValuesUseTheRequestPathCanonicalForm(): void
    {
        $compiled = $this->compiler->compile([self::rule('P', [
            ['target' => 'path', 'op' => 'prefix', 'value' => '/Customer/Address_File/Upload'],
        ])]);
        $this->assertSame(['customer/address/file/upload'], $compiled['rules'][0]['conditions'][0]['values']);
    }

    public function testMarksPatternsSafeToScanJoinedValues(): void
    {
        $scan = function (string $pattern): bool {
            $compiled = $this->compiler->compile([self::rule('S', [['target' => 'input.values', 'op' => 'regex', 'value' => $pattern]])]);
            return $compiled['rules'][0]['conditions'][0]['scan'][0];
        };
        $this->assertTrue($scan('~evil~i'));
        $this->assertTrue($scan('~[\w$]+\s*\(~i'));
        $this->assertTrue($scan('~[^<>]x~'));
        $this->assertTrue($scan('~cost\$5~'));
        $this->assertFalse($scan('~^admin~'));
        $this->assertFalse($scan('~admin$~'));
        $this->assertFalse($scan('~\Aadmin~'));
        $this->assertFalse($scan('~admin\z~'));
    }

    public function testRegexLiteralMayBeAListOfAlternatives(): void
    {
        $compiled = $this->compiler->compile([self::rule('L', [
            ['target' => 'input.values', 'op' => 'regex', 'value' => '~(sleep|benchmark)\(~i', 'literal' => ['Sleep', '', 'BENCHMARK']],
        ])]);
        $this->assertSame(['sleep', 'benchmark'], $compiled['rules'][0]['conditions'][0]['literals']);
    }
}
