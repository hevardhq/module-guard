<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Benchmark;

use Hevard\Guard\Api\RuleSourceInterface;
use Hevard\Guard\Model\RequestData;
use Hevard\Guard\Model\RequestDataBuilder;
use Hevard\Guard\Model\RequestMatcher;
use Hevard\Guard\Model\RuleCompiler;
use Hevard\Guard\Model\RuleProvider;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Per-request cost of the guard (load compiled rules + select + build input + match).
 * Run explicitly, with OPcache on like production:
 *   php -d opcache.enable_cli=1 vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist --no-extensions app/code/Hevard/Guard/Test/Benchmark
 */
class MatchingBenchmarkTest extends TestCase
{
    private const ITERATIONS = 10000;
    private const WARMUP = 500;
    /** Budgets per request (spec §4.11, adjusted 2026-12-16): [p50, p95] in µs. */
    private const BUDGET_NO_BODY = [50.0, 200.0];
    private const BUDGET_BODY = [100.0, 200.0];
    private const BUDGET_STRESS_P95 = 200.0;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/hevard_guard_bench_' . uniqid('', true);
        mkdir($this->root . '/var', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/var/hevard_guard/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->root . '/var/hevard_guard');
        @rmdir($this->root . '/var');
        @rmdir($this->root);
    }

    /**
     * @dataProvider customRuleCounts
     */
    #[DataProvider('customRuleCounts')]
    public function testPerRequestCostIsWithinBudget(int $customCount): void
    {
        $bundledFile = dirname(__DIR__, 2) . '/etc/rules/bundled.json';
        $sources = [
            'bundled' => new class ($bundledFile) implements RuleSourceInterface {
                public function __construct(private readonly string $file)
                {
                }

                public function getCacheKey(): string
                {
                    return $this->file . ':' . filemtime($this->file);
                }

                public function getRules(): array
                {
                    return json_decode((string)file_get_contents($this->file), true)['rules'];
                }
            },
            'config' => new class (self::customRules($customCount)) implements RuleSourceInterface {
                public function __construct(private readonly array $rules)
                {
                }

                public function getCacheKey(): string
                {
                    return 'custom-' . count($this->rules);
                }

                public function getRules(): array
                {
                    return $this->rules;
                }
            },
        ];
        $scopeConfig = new class implements ScopeConfigInterface {
            public function getValue($path, $scopeType = 'default', $scopeCode = null)
            {
                return null;
            }

            public function isSetFlag($path, $scopeType = 'default', $scopeCode = null)
            {
                return true;
            }
        };
        $directoryList = new DirectoryList($this->root);
        $logger = new NullLogger();
        $compiler = new RuleCompiler();
        $matcher = new RequestMatcher($logger);

        $address = [
            'firstname' => 'Seán', 'lastname' => "O'Brien", 'street' => ['Apt {3}', '100 Main Street'],
            'city' => 'Austin', 'region_id' => 57, 'postcode' => '78701', 'country_id' => 'US', 'telephone' => '5125550100',
            'custom_attributes' => array_map(static fn (int $i): array => ['attribute_code' => 'attr_' . $i, 'value' => str_repeat('v', 40)], range(1, 40)),
        ];
        $restBody = ['addressInformation' => [
            'shipping_address' => $address, 'billing_address' => $address,
            'shipping_method_code' => 'flatrate', 'shipping_carrier_code' => 'flatrate',
        ]];
        $graphqlBody = (string)json_encode([
            'query' => 'mutation setAddr($cartId: String!, $address: CartAddressInput!) { setShippingAddressesOnCart(input: {cart_id: $cartId, shipping_addresses: [{address: $address}]}) { cart { shipping_addresses { firstname lastname street city region { code } postcode telephone available_shipping_methods { carrier_code method_code amount { value currency } } } } } }',
            'variables' => ['cartId' => str_repeat('x', 32), 'address' => array_diff_key($address, ['custom_attributes' => 1]) + ['notes' => str_repeat('n', 900)]],
        ]);

        $profiles = [
            'frontend GET /' => ['frontend', 'GET', '/', static fn (): array => [], false],
            'frontend GET search' => ['frontend', 'GET', '/catalogsearch/result/', static fn (): array => ['q' => 'shoes'], false],
            'REST POST shipping-information ~' . round(strlen((string)json_encode($restBody)) / 1024, 1) . 'KB'
                => ['webapi_rest', 'POST', '/rest/default/V1/guest-carts/abc/shipping-information', static fn (): array => $restBody, true],
            'GraphQL POST ~' . round(strlen($graphqlBody) / 1024, 1) . 'KB (incl. json_decode)'
                => ['graphql', 'POST', '/graphql', static fn (): array => json_decode($graphqlBody, true), true],
        ];

        // Compile once, then backdate the file: OPcache skips files younger than opcache.file_update_protection (2 s),
        // measured against the request start time, which never advances in one CLI run. Under FPM the file is
        // cached 2 s after a rule change; this models that steady state.
        (new RuleProvider($scopeConfig, $logger, $compiler, $directoryList, $sources))->select('frontend', 'GET');
        foreach (glob($this->root . '/var/hevard_guard/rules_*.php') ?: [] as $file) {
            touch($file, time() - 60);
        }

        $report = [];
        foreach ($profiles as $name => [$area, $method, $path, $input, $hasBody]) {
            $timings = [];
            for ($i = 0; $i < self::WARMUP + self::ITERATIONS; $i++) {
                $start = hrtime(true);

                $provider = new RuleProvider($scopeConfig, $logger, $compiler, $directoryList, $sources);
                $selected = $provider->select($area, $method);
                if ($selected['rules'] !== []) {
                    $request = new RequestData(
                        $area,
                        $method,
                        RequestDataBuilder::normalizePath($path),
                        '203.0.113.10',
                        static fn (): array => RequestDataBuilder::collect($input())
                    );
                    foreach ($selected['rules'] as $rule) {
                        if ($matcher->matches($rule, $request) && $rule['mode'] === 'block') {
                            $this->fail("benign profile '$name' was blocked by {$rule['id']}");
                        }
                    }
                }

                if ($i >= self::WARMUP) {
                    $timings[] = (hrtime(true) - $start) / 1000;
                }
            }
            sort($timings);
            $p50 = $timings[(int)(count($timings) * 0.50)];
            $p95 = $timings[(int)(count($timings) * 0.95)];
            $report[$name] = [$p50, $p95, end($timings), count($selected['rules']), $hasBody];
        }

        $lines = [sprintf("\n[bundled + %d custom rules]\n%-52s %8s %8s %9s %6s", $customCount, 'profile', 'p50 µs', 'p95 µs', 'max µs', 'rules')];
        foreach ($report as $name => [$p50, $p95, $max, $rules, $hasBody]) {
            $lines[] = sprintf('%-52s %8.1f %8.1f %9.1f %6d', $name, $p50, $p95, $max, $rules);
        }
        $lines[] = 'opcache.enable_cli=' . ini_get('opcache.enable_cli') . ', pcre.jit=' . ini_get('pcre.jit');
        fwrite(STDERR, implode("\n", $lines) . "\n");

        foreach ($report as $name => [$p50, $p95, $max, $rules, $hasBody]) {
            if ($customCount > 0) {
                $this->assertLessThan(self::BUDGET_STRESS_P95, $p95, "$name p95 (stress)");
                continue;
            }
            [$p50Budget, $p95Budget] = $hasBody ? self::BUDGET_BODY : self::BUDGET_NO_BODY;
            $this->assertLessThan($p50Budget, $p50, "$name p50");
            $this->assertLessThan($p95Budget, $p95, "$name p95");
        }
    }

    public static function customRuleCounts(): array
    {
        return ['bundled only' => [0], 'bundled + 50 custom (stress)' => [50]];
    }

    private static function customRules(int $count): array
    {
        $rules = [];
        for ($i = 0; $i < $count; $i++) {
            $condition = match ($i % 4) {
                0 => ['target' => 'path', 'op' => 'prefix', 'value' => 'blocked/path/' . $i],
                1 => ['target' => 'ip', 'op' => 'cidr', 'value' => ['198.51.100.' . $i, '10.' . $i . '.0.0/16']],
                2 => ['target' => 'input.keys', 'op' => 'equals', 'value' => ['evil_key_' . $i]],
                default => ['target' => 'input.values', 'op' => 'regex', 'value' => '~evil-pattern-' . $i . '~i'],
            };
            $rules[] = [
                'schema' => 1, 'id' => 'custom-' . $i, 'source' => 'custom', 'mode' => 'block',
                'areas' => [], 'methods' => [], 'conditions' => [$condition],
            ];
        }
        return $rules;
    }
}
