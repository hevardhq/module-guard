<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model;

use Hevard\Guard\Api\RuleSourceInterface;
use Hevard\Guard\Model\RuleCompiler;
use Hevard\Guard\Model\RuleProvider;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RuleProviderTest extends TestCase
{
    private string $varDir;

    protected function setUp(): void
    {
        $this->varDir = sys_get_temp_dir() . '/hevard_guard_test_' . uniqid('', true);
        mkdir($this->varDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->varDir . '/hevard_guard/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->varDir . '/hevard_guard');
        is_dir($this->varDir) ? @rmdir($this->varDir) : @unlink($this->varDir);
    }

    private static function rule(string $id, array $extra = []): array
    {
        return $extra + [
            'schema' => 1, 'id' => $id, 'source' => 'test', 'mode' => 'block', 'areas' => [], 'methods' => [],
            'conditions' => [['target' => 'path', 'op' => 'prefix', 'value' => $id]],
        ];
    }

    private function source(array $rules, string $key = 'k1', bool $expectNoRulesCall = false): RuleSourceInterface
    {
        $source = $this->createMock(RuleSourceInterface::class);
        $source->method('getCacheKey')->willReturn($key);
        if ($expectNoRulesCall) {
            $source->expects($this->never())->method('getRules');
        } else {
            $source->method('getRules')->willReturn($rules);
        }
        return $source;
    }

    private function provider(array $sources, array $config = [], ?LoggerInterface $logger = null): RuleProvider
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path) => $config[$path] ?? null
        );
        $directoryList = $this->createMock(DirectoryList::class);
        $directoryList->method('getPath')->with(DirectoryList::VAR_DIR)->willReturn($this->varDir);
        return new RuleProvider(
            $scopeConfig,
            $logger ?? $this->createMock(LoggerInterface::class),
            new RuleCompiler(),
            $directoryList,
            $sources
        );
    }

    private function compiledFiles(): array
    {
        return glob($this->varDir . '/hevard_guard/rules_*.php') ?: [];
    }

    public function testMergesSourcesInOrder(): void
    {
        $provider = $this->provider([
            'a' => $this->source([self::rule('r1'), self::rule('r2')]),
            'b' => $this->source([self::rule('r3')]),
        ]);
        $this->assertSame(['r1', 'r2', 'r3'], array_column($provider->getActiveRules(), 'id'));
        $this->assertSame(['r1', 'r2', 'r3'], array_column($provider->select('frontend', 'GET')['rules'], 'id'));
    }

    public function testNewerSchemaIsSkippedAndLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')
            ->with($this->anything(), $this->callback(static fn (array $c): bool => ($c['rule'] ?? null) === 'future'));
        $provider = $this->provider(['a' => $this->source([self::rule('future', ['schema' => 2]), self::rule('now')])], [], $logger);
        $this->assertSame(['now'], array_column($provider->getActiveRules(), 'id'));
    }

    public function testLogOnlyAndDisabledOverrides(): void
    {
        $provider = $this->provider(
            ['a' => $this->source([self::rule('r1'), self::rule('r2'), self::rule('r3')])],
            ['hevard_guard/rules/log_only' => 'r1', 'hevard_guard/rules/disabled' => 'r2']
        );
        $rules = $provider->getActiveRules();
        $this->assertSame(['r1', 'r3'], array_column($rules, 'id'));
        $this->assertSame('log', $rules[0]['mode']);
        $this->assertSame('block', $rules[1]['mode']);
    }

    public function testOffRulesAreDropped(): void
    {
        $provider = $this->provider(['a' => $this->source([self::rule('r1', ['mode' => 'off']), self::rule('r2')])]);
        $this->assertSame(['r2'], array_column($provider->getActiveRules(), 'id'));
    }

    public function testCompiledFileIsWrittenThenReused(): void
    {
        $first = $this->provider(['a' => $this->source([self::rule('r1')])]);
        $this->assertSame(['r1'], array_column($first->select('frontend', 'POST')['rules'], 'id'));
        $this->assertCount(1, $this->compiledFiles());

        $second = $this->provider(['a' => $this->source([], 'k1', true)]);
        $this->assertSame(['r1'], array_column($second->select('frontend', 'POST')['rules'], 'id'));
    }

    public function testKeyChangeWritesNewFileAndRemovesStaleOld(): void
    {
        $this->provider(['a' => $this->source([self::rule('r1')], 'k1')])->select('frontend', 'GET');
        $old = $this->compiledFiles();
        touch($old[0], time() - 7200);
        $this->provider(['a' => $this->source([self::rule('r2')], 'k2')])->select('frontend', 'GET');
        $new = $this->compiledFiles();
        $this->assertCount(1, $new);
        $this->assertNotSame($old, $new);
    }

    public function testRecentFilesFromOtherNodesAreKept(): void
    {
        // var/ shared by servers whose keys differ: a fresh foreign file must survive, a stale one is cleaned up.
        mkdir($this->varDir . '/hevard_guard', 0777, true);
        $fresh = $this->varDir . '/hevard_guard/rules_othernode.php';
        $stale = $this->varDir . '/hevard_guard/rules_stale.php';
        file_put_contents($fresh, '<?php return [];');
        file_put_contents($stale, '<?php return [];');
        touch($stale, time() - 7200);
        $this->provider(['a' => $this->source([self::rule('r1')])])->select('frontend', 'GET');
        $this->assertFileExists($fresh);
        $this->assertFileDoesNotExist($stale);
    }

    public function testOverrideChangeChangesKey(): void
    {
        $this->provider(['a' => $this->source([self::rule('r1')])])->select('frontend', 'GET');
        $old = $this->compiledFiles();
        $provider = $this->provider(['a' => $this->source([self::rule('r1')])], ['hevard_guard/rules/disabled' => 'r1']);
        $this->assertSame([], $provider->select('frontend', 'GET')['rules']);
        $this->assertNotSame($old, $this->compiledFiles());
    }

    public function testCompiledFileIsPlainPhpData(): void
    {
        $provider = $this->provider(['a' => $this->source([self::rule('r1')])]);
        $provider->select('frontend', 'GET');
        $file = $this->compiledFiles()[0];
        $this->assertStringStartsWith('<?php return ', (string)file_get_contents($file));
        $this->assertSame((new RuleCompiler())->compile($provider->getActiveRules()), include $file);
    }

    public function testUnwritableDirFallsBackToMemory(): void
    {
        rmdir($this->varDir);
        touch($this->varDir); // a regular file where the var dir should be: mkdir must fail
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $provider = $this->provider(['a' => $this->source([self::rule('r1')])], [], $logger);
        $this->assertSame(['r1'], array_column($provider->select('frontend', 'GET')['rules'], 'id'));
        $this->assertSame(['r1'], array_column($provider->select('graphql', 'GET')['rules'], 'id'));
    }

    public function testDroppedRulesAreLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with($this->anything(), $this->callback(static fn (array $c): bool => ($c['rule'] ?? null) === 'broken'));
        $provider = $this->provider(['a' => $this->source([self::rule('broken', ['conditions' => []]), self::rule('ok')])], [], $logger);
        $this->assertSame(['ok'], array_column($provider->select('frontend', 'GET')['rules'], 'id'));
    }

    public function testLaterSourceReplacesSameId(): void
    {
        $rules = $this->provider([
            'bundled' => $this->source([self::rule('a')]),
            'feed' => $this->source([self::rule('a', ['mode' => 'log', 'source' => 'feed'])]),
        ])->getActiveRules();
        $this->assertCount(1, $rules);
        $this->assertSame(['feed', 'log'], [$rules[0]['source'], $rules[0]['mode']]);
    }

    public function testSourceOffBeatsOwnerLogOnly(): void
    {
        $rules = $this->provider(
            ['feed' => $this->source([self::rule('a', ['mode' => 'off'])])],
            [RuleProvider::XML_PATH_LOG_ONLY => 'a']
        )->getActiveRules();
        $this->assertSame([], $rules);
    }

    public function testNewerSchemaFeedCopyKeepsBuiltIn(): void
    {
        $rules = $this->provider([
            'bundled' => $this->source([self::rule('a')]),
            'feed' => $this->source([self::rule('a', ['schema' => 2, 'source' => 'feed'])]),
        ])->getActiveRules();
        $this->assertSame(['test'], array_column($rules, 'source'));
    }

    public function testHigherRevWinsInEitherOrder(): void
    {
        $rules = $this->provider([
            'bundled' => $this->source([self::rule('a', ['rev' => 4])]),
            'feed' => $this->source([self::rule('a', ['rev' => 3, 'mode' => 'log', 'source' => 'feed'])]),
        ])->getActiveRules();
        $this->assertSame(['test', 'block'], [$rules[0]['source'], $rules[0]['mode']]);

        $winner = RuleProvider::resolve([[self::rule('a', ['rev' => 2])], [self::rule('a', ['rev' => 5, 'source' => 'feed'])]]);
        $this->assertSame('feed', $winner['a']['source']);
    }

    public function testRevTieKeepsLaterSource(): void
    {
        $winner = RuleProvider::resolve([[self::rule('a')], [self::rule('a', ['source' => 'feed'])]]);
        $this->assertSame('feed', $winner['a']['source']);
        $winner = RuleProvider::resolve([[self::rule('a', ['rev' => 2])], [self::rule('a', ['rev' => 2, 'source' => 'feed'])]]);
        $this->assertSame('feed', $winner['a']['source']);
    }

    public function testHigherBuiltInRevLiftsFeedKill(): void
    {
        $kill = ['id' => 'a', 'rev' => 3, 'mode' => 'off', 'source' => 'feed'];
        $lifted = $this->provider([
            'bundled' => $this->source([self::rule('a', ['rev' => 4])]),
            'feed' => $this->source([$kill]),
        ])->getActiveRules();
        $this->assertSame(['a'], array_column($lifted, 'id'));

        $held = $this->provider([
            'bundled' => $this->source([self::rule('a', ['rev' => 3])], 'k2'),
            'feed' => $this->source([$kill], 'k2'),
        ])->getActiveRules();
        $this->assertSame([], $held);
    }

    public function testNewerSchemaWithHigherRevKeepsBuiltIn(): void
    {
        $skipped = [];
        $winner = RuleProvider::resolve([[self::rule('a')], [self::rule('a', ['schema' => 2, 'rev' => 9, 'source' => 'feed'])]], $skipped);
        $this->assertSame('test', $winner['a']['source']);
        $this->assertSame(['a'], $skipped);
    }
}
