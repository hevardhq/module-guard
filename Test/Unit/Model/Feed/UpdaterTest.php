<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model\Feed;

use Hevard\Guard\Model\Feed\FeedException;
use Hevard\Guard\Model\Feed\Http;
use Hevard\Guard\Model\Feed\Result;
use Hevard\Guard\Model\Feed\Signature;
use Hevard\Guard\Model\Feed\State;
use Hevard\Guard\Model\Feed\Updater;
use Hevard\Guard\Model\RuleCompiler;
use Hevard\Guard\Model\RuleProvider;
use Hevard\Guard\Model\RuleSource\Bundled;
use Hevard\Guard\Plugin\RequestFilter;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class UpdaterTest extends TestCase
{
    use SignsEnvelopes;
    use InMemoryFlags;

    private const BUNDLE_URL = 'https://cdn.test/bundle.json';

    private array $config = [];
    /** @var list<callable> */
    private array $responses = [];
    /** @var list<array{method: string, url: string, body: ?string, max: int}> */
    private array $calls = [];
    private array $writes = [];
    private bool $lockFree = true;
    private array $bundledRules = [];
    private ?\Closure $onLock = null;

    protected function setUp(): void
    {
        $this->config = [
            RequestFilter::XML_PATH_ENABLED => '1',
            Updater::XML_PATH_URL => 'https://feed.test/',
        ];
        $this->bundledRules = [self::rule('x', 'bundled'), self::rule('w', 'bundled')];
    }

    private static function rule(string $id, string $source = 'feed', array $extra = []): array
    {
        return $extra + [
            'schema' => 1, 'id' => $id, 'source' => $source, 'mode' => 'block', 'areas' => [], 'methods' => [],
            'conditions' => [['target' => 'path', 'op' => 'prefix', 'value' => $id]],
        ];
    }

    private function updater(): Updater
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(fn (string $path) => $this->config[$path] ?? null);
        $scopeConfig->method('isSetFlag')->willReturnCallback(fn (string $path) => (bool)($this->config[$path] ?? false));
        $writer = $this->createMock(WriterInterface::class);
        $writer->method('save')->willReturnCallback(function (string $path, $value): void {
            $this->writes[] = $path;
            $this->config[$path] = $value;
        });
        $state = new State($this->flagManager(), $writer, $this->createMock(TypeListInterface::class));
        $deployment = $this->createMock(DeploymentConfig::class);
        $signature = new Signature($deployment, ['test-1' => self::publicKey()], ['rules-1' => self::rulesPublicKey()]);
        $http = $this->createMock(Http::class);
        $http->method('request')->willReturnCallback(function (string $method, string $url, ?string $body, int $max): array {
            $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body, 'max' => $max];
            $next = array_shift($this->responses) ?? throw new \LogicException('No response queued for ' . $url);
            return $next(json_decode((string)$body, true));
        });
        $stores = [];
        foreach (['https://a.test/', 'https://a.test/', 'https://b.test/'] as $url) {
            $store = $this->createMock(Store::class);
            $store->method('getBaseUrl')->willReturn($url);
            $stores[] = $store;
        }
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStores')->with(false)->willReturn($stores);
        $metadata = $this->createMock(ProductMetadataInterface::class);
        $metadata->method('getVersion')->willReturn('2.4.8-p5');
        $metadata->method('getEdition')->willReturn('Community');
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->method('lock')->willReturnCallback(function (): bool {
            if ($this->onLock !== null) {
                ($this->onLock)();
            }
            return $this->lockFree;
        });
        $bundled = $this->createMock(Bundled::class);
        $bundled->method('getRules')->willReturnCallback(fn () => $this->bundledRules);
        $bundled->method('getVersion')->willReturn('2026.12.15');

        return new Updater(
            $scopeConfig, $state, $signature, $http, $storeManager, $metadata, $lock, $bundled, new RuleCompiler(),
            $this->createMock(LoggerInterface::class)
        );
    }

    private function state(): array
    {
        return $this->flags[State::FLAG] ?? [];
    }

    private function installedBundle(): ?array
    {
        return $this->flags[State::BUNDLE_FLAG] ?? null;
    }

    /**
     * Queues a signed manifest that echoes the request's nonce and install_id.
     */
    private function queueManifest(array $overrides = [], string $keyId = 'test-1'): void
    {
        $this->responses[] = static function (array $request) use ($overrides, $keyId): array {
            $payload = array_replace([
                'protocol' => 1,
                'nonce' => $request['nonce'],
                'install_id' => $request['install_id'],
                'issued_at' => '2026-12-19T10:00:00Z',
                'license' => ['status' => 'none', 'licensed_to' => null, 'expires_at' => null, 'manage_url' => null],
                'rules' => null,
                'messages' => [],
            ], $overrides);
            return ['status' => 200, 'body' => self::envelope(json_encode($payload), $keyId)];
        };
    }

    /**
     * Queues manifest + bundle download; returns the manifest "rules" object used.
     */
    private function queueBundle(string $version, array $rules, array $ruleOverrides = [], ?string $bytes = null): array
    {
        $bytes ??= json_encode(['rules_version' => $version, 'rules' => $rules]);
        $manifestRules = array_replace(
            ['version' => $version, 'url' => self::BUNDLE_URL, 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes),
                'key_id' => 'rules-1', 'signature' => self::signRules($bytes)],
            $ruleOverrides
        );
        $this->queueManifest(['rules' => $manifestRules]);
        $this->responses[] = static fn () => ['status' => 200, 'body' => $bytes];
        return $manifestRules;
    }

    private function queueStatus(int $status): void
    {
        $this->responses[] = static fn () => ['status' => $status, 'body' => ''];
    }

    public function testModuleOffMakesNoCall(): void
    {
        $this->config[RequestFilter::XML_PATH_ENABLED] = '0';
        $result = $this->updater()->run();
        $this->assertSame(Result::DISABLED, $result->status);
        $this->assertSame('Hevard Guard is turned off.', $result->message);
        $this->assertSame([], $this->calls);
    }

    public function testEveryRunChecksIn(): void
    {
        // The hourly cron (Cron\CheckIn) decides when; the server's answer never schedules anything.
        $this->queueManifest(['next_check_seconds' => 604800]);
        $this->queueManifest();
        $this->assertSame(Result::OK, $this->updater()->run()->status);
        $this->assertSame(Result::OK, $this->updater()->run()->status);
        $this->assertCount(2, $this->calls);
        $this->assertArrayNotHasKey('next_check', $this->state());
    }

    public function testBusyLockMakesNoCall(): void
    {
        $this->lockFree = false;
        $this->assertSame(Result::BUSY, $this->updater()->run()->status);
        $this->assertSame([], $this->calls);
    }

    public function testRequestBodyFields(): void
    {
        $this->queueManifest();
        $this->updater()->run();
        $call = $this->calls[0];
        $this->assertSame(['POST', 'https://feed.test/v1/check', 65536], [$call['method'], $call['url'], $call['max']]);
        $body = json_decode($call['body'], true);
        $this->assertSame(
            ['protocol', 'nonce', 'install_id', 'license_key', 'store_urls', 'module_version', 'rules_version',
                'bundled_rules_version', 'magento'],
            array_keys($body)
        );
        $this->assertSame(1, $body['protocol']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}$/', $body['nonce']);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $body['install_id']
        );
        $this->assertNull($body['license_key']);
        $this->assertSame(hash('sha256', ''), $this->state()['key_hash']);
        $this->assertSame(['https://a.test/', 'https://b.test/'], $body['store_urls']);
        $this->assertSame('1.0.0', $body['module_version']);
        $this->assertNull($body['rules_version']);
        $this->assertSame('2026.12.15', $body['bundled_rules_version']);
        $this->assertSame(['version' => '2.4.8-p5', 'edition' => 'Community'], $body['magento']);
    }

    public function testLicenseKeyIsTrimmedAndSent(): void
    {
        $this->config[Updater::XML_PATH_KEY] = '  HGK-1  ';
        $this->queueManifest(['license' => ['status' => 'valid', 'licensed_to' => 'Example Ltd', 'expires_at' => null, 'manage_url' => 'https://h.test/m']]);
        $this->updater()->run();
        $this->assertSame('HGK-1', json_decode($this->calls[0]['body'], true)['license_key']);
        $this->assertSame('valid', $this->state()['license']['status']);
        $this->assertSame(hash('sha256', 'HGK-1'), $this->state()['key_hash']);
        $this->assertSame('HGK-1', $this->updater()->licenseKey());
        $this->assertSame('Example Ltd', $this->state()['license']['licensed_to']);
        $this->assertNull($this->state()['license']['plan']);
    }

    public function testPlanNameIsKeptWhenAString(): void
    {
        $this->queueManifest(['license' => ['status' => 'valid', 'plan' => 'Pro']]);
        $this->updater()->run();
        $this->assertSame('Pro', $this->state()['license']['plan']);
        // A wrong type is ignored, not a reason to reject the rules.
        $this->queueManifest(['license' => ['status' => 'valid', 'plan' => ['Pro']]]);
        $this->assertSame(Result::OK, $this->updater()->run()->status);
        $this->assertNull($this->state()['license']['plan']);
    }

    public function testNonceIsNewEachRunAndInstallIdIsKept(): void
    {
        $this->queueManifest();
        $this->queueManifest();
        $this->updater()->run();
        $this->updater()->run();
        [$a, $b] = array_map(static fn ($c) => json_decode($c['body'], true), $this->calls);
        $this->assertSame($a['install_id'], $b['install_id']);
        $this->assertNotSame($a['nonce'], $b['nonce']);
    }

    public function testSuccessInstallsBundle(): void
    {
        $manifest = $this->queueBundle('v1', [self::rule('f1')]);
        $result = $this->updater()->run();
        $this->assertSame(Result::OK, $result->status, $result->message);
        $this->assertSame(['GET', self::BUNDLE_URL, $manifest['size']], [$this->calls[1]['method'], $this->calls[1]['url'], $this->calls[1]['max']]);
        $this->assertSame('v1', $this->installedBundle()['version']);
        $this->assertSame(['f1'], array_column($this->installedBundle()['rules'], 'id'));
        $this->assertStringStartsWith($manifest['sha256'] . ':', $this->config[State::XML_PATH_INSTALLED]);
        $this->assertNull($this->state()['last_error']);

        $this->queueManifest();
        $this->updater()->run();
        $this->assertSame('v1', json_decode($this->calls[2]['body'], true)['rules_version']);
    }

    public function testSameVersionSkipsDownload(): void
    {
        $manifest = $this->queueBundle('v1', [self::rule('f1')]);
        $this->updater()->run();
        $this->queueManifest(['rules' => $manifest]);
        $this->assertSame(Result::OK, $this->updater()->run()->status);
        $this->assertCount(3, $this->calls);
    }

    public function testNullRulesKeepsInstalledBundle(): void
    {
        $this->queueBundle('v1', [self::rule('f1')]);
        $this->updater()->run();
        $this->queueManifest(['rules' => null]);
        $this->updater()->run();
        $this->assertSame('v1', $this->installedBundle()['version']);
    }

    private function assertRejectedKeepingBundle(string $messagePart): void
    {
        $result = $this->updater()->run();
        $this->assertSame(Result::ERROR, $result->status);
        $this->assertStringContainsString($messagePart, $result->message);
        $this->assertSame($result->message, $this->state()['last_error']);
        $this->assertSame('v1', $this->installedBundle()['version']);
    }

    private function installV1(): void
    {
        $this->queueBundle('v1', [self::rule('f1')]);
        $this->updater()->run();
    }

    public function testBadSignatureKeepsBundle(): void
    {
        $this->installV1();
        // Signed bytes, then a payload changed after signing.
        $this->responses = [static function (array $request): array {
            $payload = json_encode(['protocol' => 1, 'nonce' => $request['nonce'], 'install_id' => $request['install_id']]);
            $envelope = json_decode(self::envelope($payload), true);
            $envelope['payload'] = base64_encode($payload . ' ');
            return ['status' => 200, 'body' => json_encode($envelope)];
        }];
        $this->assertRejectedKeepingBundle('invalid signature');
    }

    public function testUnknownKeyIdKeepsBundle(): void
    {
        $this->installV1();
        $this->queueManifest([], 'other-key');
        $this->assertRejectedKeepingBundle('unknown key');
    }

    public function testWrongNonceRejected(): void
    {
        $this->installV1();
        $this->queueManifest(['nonce' => 'AAAAAAAAAAAAAAAAAAAAAA']);
        $this->assertRejectedKeepingBundle('does not match this request');
    }

    public function testWrongInstallIdRejected(): void
    {
        $this->installV1();
        $this->queueManifest(['install_id' => '3f2b8c1e-6a4d-4e0f-9b7a-2c5d8e1f0a9b']);
        $this->assertRejectedKeepingBundle('does not match this request');
    }

    public function testShaMismatchKeepsBundle(): void
    {
        $this->installV1();
        $this->queueBundle('v2', [self::rule('f2')], ['sha256' => str_repeat('0', 64)]);
        $this->assertRejectedKeepingBundle('checksum');
    }

    /**
     * A taken-over server can sign any manifest, but not a rule file.
     */
    public function testRuleFileSignedWithServerKeyKeepsBundle(): void
    {
        $this->installV1();
        $bytes = json_encode(['rules_version' => 'v2', 'rules' => []]);
        $signature = self::signRules($bytes, sodium_crypto_sign_secretkey(self::keyPair()));
        $this->queueBundle('v2', [], ['signature' => $signature], $bytes);
        $this->assertRejectedKeepingBundle('Rule bundle has an invalid signature');
        $this->queueBundle('v2', [], ['key_id' => 'test-1', 'signature' => $signature], $bytes);
        $this->assertRejectedKeepingBundle('Rule bundle is signed with an unknown key');
    }

    public function testSizeMismatchKeepsBundle(): void
    {
        $this->installV1();
        $bytes = json_encode(['rules_version' => 'v2', 'rules' => []]);
        $this->queueBundle('v2', [], ['size' => strlen($bytes) + 5], $bytes);
        $this->assertRejectedKeepingBundle('size');
    }

    public function testManifestSizeOverCapRejected(): void
    {
        $this->installV1();
        $this->queueManifest(['rules' => ['version' => 'v2', 'url' => self::BUNDLE_URL, 'sha256' => str_repeat('a', 64), 'size' => 2097153,
            'key_id' => 'rules-1', 'signature' => 'x']]);
        $this->assertRejectedKeepingBundle('Invalid response');
        $this->assertCount(3, $this->calls);
    }

    public function testBundleVersionMismatchRejected(): void
    {
        $this->installV1();
        $bytes = json_encode(['rules_version' => 'v3', 'rules' => []]);
        $this->queueBundle('v2', [], [], $bytes);
        $this->assertRejectedKeepingBundle('version');
    }

    public function testBundleNotJsonRejected(): void
    {
        $this->installV1();
        $this->queueBundle('v2', [], [], 'not json');
        $this->assertRejectedKeepingBundle('not a valid rule bundle');
    }

    /**
     * @dataProvider badPayloads
     */
    #[DataProvider('badPayloads')]
    public function testRejectsBadPayloadShapes(array $overrides): void
    {
        $this->installV1();
        $this->queueManifest($overrides);
        $this->assertRejectedKeepingBundle('Invalid response');
    }

    public static function badPayloads(): array
    {
        $rules = ['version' => 'v2', 'url' => self::BUNDLE_URL, 'sha256' => str_repeat('a', 64), 'size' => 10,
            'key_id' => 'rules-1', 'signature' => 'x'];
        return [
            'http rules url' => [['rules' => ['url' => 'http://evil.example/b.json'] + $rules]],
            'uppercase sha' => [['rules' => ['sha256' => str_repeat('A', 64)] + $rules]],
            'rule signature missing' => [['rules' => array_diff_key($rules, ['signature' => 1])]],
            'rule key id missing' => [['rules' => array_diff_key($rules, ['key_id' => 1])]],
            'rules string' => [['rules' => 'v2']],
            'version int' => [['rules' => ['version' => 2] + $rules]],
            'license missing' => [['license' => null]],
            'status int' => [['license' => ['status' => 1]]],
            'messages string' => [['messages' => 'hi']],
        ];
    }

    public function testProtocolStringRejected(): void
    {
        $this->installV1();
        $this->queueManifest(['protocol' => '1']);
        $this->assertRejectedKeepingBundle('does not match this request');
    }

    public function testSkipsMalformedRules(): void
    {
        $this->queueBundle('v1', [1, ['id' => 5], ['id' => ''], self::rule('custom-1'), self::rule('ok-1')]);
        $this->assertSame(Result::OK, $this->updater()->run()->status);
        $this->assertSame(['ok-1'], array_column($this->installedBundle()['rules'], 'id'));
    }

    public function testBundleRulesNotAListRejected(): void
    {
        $this->installV1();
        $bytes = json_encode(['rules_version' => 'v2', 'rules' => 'nope']);
        $this->queueBundle('v2', [], [], $bytes);
        $this->assertRejectedKeepingBundle('not a valid rule bundle');
    }

    public function testTransportErrorIsRecorded(): void
    {
        $this->responses[] = static fn () => throw new FeedException('Could not reach https://feed.test/v1/check: timeout');
        $result = $this->updater()->run();
        $this->assertSame(Result::ERROR, $result->status);
        $this->assertStringContainsString('Could not reach', $this->state()['last_error']);
    }

    public function testUnexpectedThrowableIsContained(): void
    {
        $this->responses[] = static fn () => throw new \TypeError('boom');
        $result = $this->updater()->run();
        $this->assertSame(Result::ERROR, $result->status);
        $this->assertSame('Update check failed, see var/log/hevard_guard.log', $result->message);
    }

    public function testBadRequestMessage(): void
    {
        $this->queueStatus(400);
        $this->assertSame('Update server rejected the request (HTTP 400).', $this->updater()->run()->message);
    }

    public function testSuccessClearsError(): void
    {
        $this->queueStatus(500);
        $this->updater()->run();
        $this->queueManifest();
        $this->updater()->run();
        $this->assertNull($this->state()['last_error']);
        $this->assertNotNull($this->state()['last_success']);
    }

    public function testTooOldProtocol(): void
    {
        $this->installV1();
        $this->queueManifest(['protocol' => 2, 'license' => ['status' => 'revoked']]);
        $this->assertRejectedKeepingBundle(
            'This Hevard Guard version is too old for the update server. Please update the module.'
        );
        $this->assertSame('none', $this->state()['license']['status']);
    }

    public function testMessagesSanitised(): void
    {
        $messages = [
            ['id' => 'm1', 'level' => 'critical', 'text' => str_repeat('é', 600), 'url' => 'https://h.test/1'],
            ['id' => 'm2', 'level' => 'shout', 'text' => '<b>hi</b>', 'url' => 'javascript:alert(1)'],
            ['id' => '', 'level' => 'info', 'text' => 'no id'],
            'junk',
            ['id' => 'm3', 'level' => 'warning', 'text' => 't3'],
            ['id' => 'm4', 'level' => 'info', 'text' => 't4', 'url' => 'http://h.test/'],
            ['id' => 'm5', 'level' => 'info', 'text' => 't5'],
            ['id' => 'm6', 'level' => 'info', 'text' => 't6'],
        ];
        $this->queueManifest(['messages' => $messages]);
        $this->updater()->run();
        $saved = $this->state()['messages'];
        $this->assertSame(['m1', 'm2', 'm3', 'm4', 'm5'], array_column($saved, 'id'));
        $this->assertSame(500, mb_strlen($saved[0]['text']));
        $this->assertSame('https://h.test/1', $saved[0]['url']);
        $this->assertSame(['info', null, '<b>hi</b>'], [$saved[1]['level'], $saved[1]['url'], $saved[1]['text']]);
        $this->assertNull($saved[3]['url']);
    }

    public function testChangedOverrides(): void
    {
        $this->config[RuleProvider::XML_PATH_DISABLED] = 'x,z';
        $this->config[RuleProvider::XML_PATH_LOG_ONLY] = 'w';
        // v1: replaces bundled x, adds y (not overridden) and z (overridden); w untouched.
        $this->queueBundle('v1', [self::rule('x', 'feed', ['mode' => 'log']), self::rule('y'), self::rule('z')]);
        $this->updater()->run();
        $this->assertSame(['x', 'z'], $this->state()['changed_overrides']);

        $this->flags[State::FLAG]['changed_overrides'] = [];
        // v2: same x, drops z, y changes (not overridden).
        $this->queueBundle('v2', [self::rule('x', 'feed', ['mode' => 'log']), self::rule('y', 'feed', ['mode' => 'log'])]);
        $this->updater()->run();
        $this->assertSame(['z'], $this->state()['changed_overrides']);
    }

    public function testDropsRuleWithInvalidRev(): void
    {
        $this->queueBundle('v1', [
            self::rule('a', 'feed', ['rev' => '4']),
            self::rule('b', 'feed', ['rev' => -1]),
            self::rule('c', 'feed', ['rev' => 4.5]),
            self::rule('d', 'feed', ['rev' => 0]),
            self::rule('e', 'feed', ['rev' => 3, 'mode' => 'off']),
        ]);
        $this->updater()->run();
        $this->assertSame(['d', 'e'], array_column($this->installedBundle()['rules'], 'id'));
    }

    public function testChangedOverridesIgnoresFeedCopyBeatenByBuiltIn(): void
    {
        // Built-in x at rev 2: a rev 1 downloaded copy never takes effect, so the owner's override of x is not flagged.
        $this->bundledRules = [self::rule('x', 'bundled', ['rev' => 2])];
        $this->config[RuleProvider::XML_PATH_DISABLED] = 'x';
        $this->queueBundle('v1', [self::rule('x', 'feed', ['rev' => 1, 'mode' => 'log'])]);
        $this->updater()->run();
        $this->assertSame([], $this->state()['changed_overrides']);
    }

    public function testNeverWritesOwnerPaths(): void
    {
        $this->config[RuleProvider::XML_PATH_DISABLED] = 'x';
        $this->queueBundle('v1', [self::rule('x', 'feed', ['mode' => 'off'])]);
        $this->updater()->run();
        $this->assertSame([State::XML_PATH_INSTALLED], array_values(array_unique($this->writes)));
    }

    /**
     * A rule the compiler can't use must never reach the store: it would fail every request open
     * (Magento turns the compiler's warnings into exceptions) or silently replace a built-in rule.
     */
    public function testDropsRulesThatWouldNotCompile(): void
    {
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            $this->queueBundle('v1', [
                self::rule('bad-mode-array', 'feed', ['mode' => ['block']]),
                self::rule('bad-mode-case', 'feed', ['mode' => 'Block']),
                self::rule('bad-areas', 'feed', ['areas' => [['frontend']]]),
                self::rule('bad-value', 'feed', ['conditions' => [['target' => 'path', 'op' => 'prefix', 'value' => [['x']]]]]),
                self::rule('bad-literal', 'feed', ['conditions' => [['target' => 'input.values', 'op' => 'regex', 'value' => '~x~', 'literal' => [['x']]]]]),
                self::rule('bad-title', 'feed', ['title' => ['x']]),
                self::rule('x', 'feed', ['conditions' => [['target' => 'path', 'op' => 'regex', 'value' => '~(unclosed~']]]),
                ['schema' => 1, 'id' => 'w', 'mode' => 'off'],
                self::rule('future', 'feed', ['schema' => 2, 'conditions' => [['target' => 'header', 'op' => 'new', 'value' => 'x']]]),
                self::rule('ok-1'),
            ]);
            $result = $this->updater()->run();
        } finally {
            restore_error_handler();
        }
        $this->assertSame(Result::OK, $result->status, $result->message);
        // x (broken copy of a built-in rule) is dropped, so the built-in x keeps working.
        $this->assertSame(['w', 'future', 'ok-1'], array_column($this->installedBundle()['rules'], 'id'));
    }

    public function testStateIsReadAfterTakingTheLock(): void
    {
        $this->flags[State::FLAG] = ['changed_overrides' => []];
        // Another run finishes between our first read and our lock.
        $this->onLock = function (): void {
            $this->flags[State::FLAG]['changed_overrides'] = ['cve-a'];
        };
        $this->queueManifest();
        $this->updater()->run();
        $this->assertSame(['cve-a'], $this->state()['changed_overrides']);
    }
}
