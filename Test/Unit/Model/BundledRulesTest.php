<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model;

use Hevard\Guard\Model\RequestData;
use Hevard\Guard\Model\RequestDataBuilder;
use Hevard\Guard\Model\RequestMatcher;
use Hevard\Guard\Model\RuleCompiler;
use Hevard\Guard\Model\RuleSource\Bundled;
use Magento\Framework\Module\Dir\Reader;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class BundledRulesTest extends TestCase
{
    private const ALLOWED = [
        'path' => ['equals', 'prefix', 'contains', 'regex'],
        'ip' => ['cidr'],
        'input.keys' => ['equals'],
        'input.values' => ['equals', 'prefix', 'contains', 'regex'],
    ];

    private function rules(): array
    {
        $reader = $this->createMock(Reader::class);
        $reader->method('getModuleDir')->willReturn(dirname(__DIR__, 3) . '/etc');
        return (new Bundled($reader, new Json()))->getRules();
    }

    /**
     * @return array[] every compiled rule that matches, in order
     */
    private function matching(string $area, string $method, string $path, array $input): array
    {
        $compiler = new RuleCompiler();
        $selected = $compiler->select($compiler->compile($this->rules()), $area, $method);
        $request = new RequestData(
            $area,
            $method,
            RequestDataBuilder::normalizePath($path),
            '203.0.113.10',
            static fn (): array => RequestDataBuilder::collect($input)
        );
        $matcher = new RequestMatcher($this->createMock(LoggerInterface::class));
        return array_values(array_filter($selected['rules'], static fn (array $r): bool => $matcher->matches($r, $request)));
    }

    public function testEveryRuleIsWellFormed(): void
    {
        $rules = $this->rules();
        $this->assertNotEmpty($rules);
        $ids = [];
        foreach ($rules as $rule) {
            $this->assertSame(1, $rule['schema'] ?? null);
            $this->assertNotEmpty($rule['id'] ?? '');
            $this->assertNotEmpty($rule['title'] ?? '', $rule['id']);
            $this->assertNotEmpty($rule['cve'] ?? '', $rule['id']);
            $this->assertContains($rule['mode'] ?? '', ['block', 'log', 'off'], $rule['id']);
            $this->assertNotEmpty($rule['conditions'] ?? [], $rule['id']);
            foreach ($rule['conditions'] as $condition) {
                $this->assertArrayHasKey($condition['target'], self::ALLOWED, $rule['id']);
                $this->assertContains($condition['op'], self::ALLOWED[$condition['target']], $rule['id']);
                if ($condition['op'] === 'regex') {
                    foreach ((array)$condition['value'] as $pattern) {
                        $this->assertNotFalse(@preg_match($pattern, ''), $rule['id'] . ': ' . $pattern);
                    }
                }
            }
            $ids[] = $rule['id'];
        }
        $this->assertSame($ids, array_unique($ids));
        $this->assertSame([], (new RuleCompiler())->compile($rules)['dropped']);
    }

    /**
     * @dataProvider attackProvider
     */
    #[DataProvider('attackProvider')]
    public function testAttackIsBlocked(string $area, string $method, string $path, array $input, string $expectedId): void
    {
        $matches = $this->matching($area, $method, $path, $input);
        $this->assertNotEmpty($matches, 'nothing matched');
        $this->assertSame($expectedId, $matches[0]['id']);
        $this->assertSame('block', $matches[0]['mode']);
    }

    public static function attackProvider(): array
    {
        $cosmic = ['address' => ['totalsReader' => ['collectorList' => ['totalCollector' => [
            'sourceData' => ['data' => 'http://x/evil.dtd', 'dataIsURL' => true, 'options' => 12345678],
        ]]]]];
        $cosmicSnake = ['address' => ['totals_reader' => ['collector_list' => ['total_collector' => [
            'source_data' => ['data' => 'http://x/evil.dtd', 'data_is_url' => true],
        ]]]]];
        return [
            'sessionreaper upload' => ['frontend', 'POST', '/customer/address_file/upload/', [], 'cve-2025-54236-upload-path'],
            'sessionreaper upload, mixed case' => ['frontend', 'POST', '/Customer/Address_File/Upload', [], 'cve-2025-54236-upload-path'],
            'sessionreaper upload, alternate controller split' => ['frontend', 'POST', '/customer/address/file_upload', [], 'cve-2025-54236-upload-path'],
            'sessionreaper deserialization' => ['webapi_rest', 'PUT', '/rest/default/V1/guest-carts/abc/order', [
                'paymentMethod' => ['paymentData' => ['context' => ['urlBuilder' => ['session' => [
                    'sessionConfig' => ['savePath' => 'media/customer_address'],
                ]]]]],
            ], 'cve-2025-54236-session-config'],
            'cosmicsting' => ['webapi_rest', 'POST', '/rest/V1/guest-carts/abc/estimate-shipping-methods', $cosmic, 'cve-2024-34102-sourcedata'],
            'cosmicsting snake_case' => ['webapi_rest', 'POST', '/rest/V1/guest-carts/abc/estimate-shipping-methods', $cosmicSnake, 'cve-2024-34102-sourcedata'],
            'cosmicsting graphql variables string' => ['graphql', 'GET', '/graphql', [
                'query' => 'query { x }', 'variables' => json_encode($cosmic),
            ], 'cve-2024-34102-sourcedata'],
            'trojanorder checkout' => ['webapi_rest', 'POST', '/rest/default/V1/guest-carts/abc/shipping-information', [
                'addressInformation' => ['shipping_address' => ['firstname' => '{{var this.getTemplateFilter().filter(x)}}']],
            ], 'cve-2022-24086-template-directive-rest'],
            'trojanorder logged-in checkout, all store code' => ['webapi_rest', 'POST', '/rest/all/V1/carts/mine/billing-address', [
                'address' => ['firstname' => '{{var this.getTemplateFilter().filter(x)}}'],
            ], 'cve-2022-24086-template-directive-rest'],
            'trojanorder customer registration' => ['webapi_rest', 'POST', '/rest/V1/customers', [
                'customer' => ['firstname' => '{{template config_path="web/unsecure/base_url"}}'],
            ], 'cve-2022-24086-template-directive-rest'],
            'trojanorder soap' => ['webapi_soap', 'POST', '/soap/default', [
                'services' => 'checkoutGuestShippingInformationManagementV1', 'firstname' => '{{var this.getTemplateFilter()}}',
            ], 'cve-2022-24086-template-directive-soap'],
            'trojanorder soap, service list' => ['webapi_soap', 'POST', '/soap/default', [
                'services' => 'cmsBlockRepositoryV1,checkoutGuestShippingInformationManagementV1', 'firstname' => '{{var this.getTemplateFilter()}}',
            ], 'cve-2022-24086-template-directive-soap'],
            'trojanorder no space after directive name' => ['webapi_rest', 'POST', '/rest/default/V1/guest-carts/abc/shipping-information', [
                'addressInformation' => ['shipping_address' => ['firstname' => '{{varthis.getTemplateFilter().filter(x)}}']],
            ], 'cve-2022-24086-template-directive-rest'],
            'trojanorder template directive glued' => ['frontend', 'POST', '/customer/account/createpost', [
                'firstname' => '{{templateconfig_path="web/unsecure/base_url"}}',
            ], 'cve-2022-24086-template-directive'],
            'trojanorder view directive' => ['frontend', 'POST', '/customer/account/createpost', ['firstname' => '{{view url="x"}}'], 'cve-2022-24086-template-directive'],
            'trojanorder newline in directive (CVE-2022-24087)' => ['graphql', 'POST', '/graphql', [
                'query' => 'mutation { x }', 'variables' => ['firstname' => "{{var\nthis.getTemplateFilter().filter(x)}}"],
            ], 'cve-2022-24086-template-directive'],
            'trojanorder b2b negotiable cart' => ['webapi_rest', 'POST', '/rest/default/V1/negotiable-carts/12/shipping-information', [
                'addressInformation' => ['shipping_address' => ['firstname' => '{{var this.getTemplateFilter()}}']],
            ], 'cve-2022-24086-template-directive-rest'],
            'cosmicsting url form (dataIsURL)' => ['webapi_rest', 'POST', '/rest/V1/guest-carts/abc/billing-address', [
                'address' => ['x' => ['data' => 'http://x/e.xml', 'dataIsURL' => true, 'options' => 2]],
            ], 'cve-2024-34102-sourcedata'],
            'async customer create with group (APSB25-08)' => ['webapi_rest', 'POST', '/rest/default/async/bulk/V1/customers', [
                ['customer' => ['email' => 'a@b.c', 'firstname' => 'a', 'lastname' => 'b', 'group_id' => 2], 'password' => 'x'],
            ], 'cve-2025-24434-async-group-id'],
            'async customer create with group, single' => ['webapi_rest', 'POST', '/rest/async/V1/customers', [
                'customer' => ['email' => 'a@b.c', 'groupId' => 2], 'password' => 'x',
            ], 'cve-2025-24434-async-group-id'],
            'blockstrap upper-case block directive' => ['frontend', 'POST', '/customer/account/createpost', ['firstname' => '{{BLOCK id="x"}}'], 'cve-2022-24086-template-directive'],
            'blockstrap inlinecss directive graphql' => ['graphql', 'POST', '/graphql', ['input' => ['firstname' => '{{ inlinecss file="a.css"}}']], 'cve-2022-24086-template-directive'],
            'blockstrap street line' => ['webapi_rest', 'POST', '/rest/default/V1/guest-carts/abc/shipping-information', [
                'addressInformation' => ['shipping_address' => ['street' => ['{{block id="x"}}']]],
            ], 'cve-2022-24086-template-directive-rest'],
            'quoted email local part, sign-up' => ['frontend', 'POST', '/customer/account/createpost', ['email' => '"<svg onload=alert(1)>"@x.com'], 'cve-2026-91013-quoted-email'],
            'quoted email local part, guest cart' => ['webapi_rest', 'PUT', '/rest/V1/guest-carts/abc/order', ['email' => '"a\\"b"@x.io', 'paymentMethod' => ['method' => 'checkmo']], 'cve-2026-91013-quoted-email'],
            'quoted email local part, graphql' => ['graphql', 'POST', '/graphql', ['query' => 'mutation { x }', 'variables' => ['email' => ' "x"@y.com']], 'cve-2026-91013-quoted-email'],
            'cosmicsting async rest' => ['webapi_rest', 'POST', '/rest/default/async/V1/guest-carts/abc/estimate-shipping-methods', $cosmic, 'cve-2024-34102-sourcedata'],
            'trojanorder graphql' => ['graphql', 'POST', '/graphql', [
                'query' => 'mutation { setShippingAddressesOnCart(input:{shipping_addresses:[{address:{firstname:"{{ block class=\'x\' }}"}}]}) { cart { id } } }',
            ], 'cve-2022-24086-template-directive'],
            'trojanorder storefront form' => ['frontend', 'POST', '/customer/address/formPost', [
                'firstname' => '{{template config_path="web/unsecure/base_url"}}',
            ], 'cve-2022-24086-template-directive'],
            'polyshell' => ['webapi_rest', 'POST', '/rest/default/V1/guest-carts/abc/items', self::polyshell('PD9waHA='), 'cve-2026-48356-file-info'],
            'stylesmuggler gadget graphql' => ['graphql', 'POST', '/graphql', [
                'query' => 'query { storeConfig { store_code } }', 'type' => '2',
                'styles' => ['first' => '../var/report/0a1b', 'generatorClass' => 'Aws\\S3\\S3Client', 'with_resolved' => [['_i_' => 'x'], 'collectEntities']],
            ], 'cve-2026-75650-styles-gadget'],
            'stylesmuggler gadget rest place order' => ['webapi_rest', 'PUT', '/rest/default/V1/guest-carts/abc/order', [
                'styles' => ['generatorClass' => 'X', 'first' => '../var/log/system.log'], 'paymentMethod' => ['method' => 'checkmo'],
            ], 'cve-2026-75650-styles-gadget'],
            'stylesmuggler gadget storefront' => ['frontend', 'POST', '/paypal/transparent/response', ['styles' => ['generatorClass' => 'X']], 'cve-2026-75650-styles-gadget'],
        ];
    }

    public function testGraphqlInlineEscapedDirectiveIsBlocked(): void
    {
        $query = 'mutation { setGuestEmailOnCart(input:{cart_id:"x", email:"\u007b\u007bvar this.getTemplateFilter()}}"}) { cart { email } } }';
        $request = new RequestData('graphql', 'POST', 'graphql', '203.0.113.10', static fn (): array => RequestDataBuilder::collect(
            ['query' => $query, 'query_decoded' => RequestDataBuilder::decodeGraphqlEscapes($query)]
        ));
        $compiler = new RuleCompiler();
        $matcher = new RequestMatcher($this->createMock(LoggerInterface::class));
        $ids = [];
        foreach ($compiler->select($compiler->compile($this->rules()), 'graphql', 'POST')['rules'] as $rule) {
            if ($matcher->matches($rule, $request)) {
                $ids[] = $rule['id'];
            }
        }
        $this->assertContains('cve-2022-24086-template-directive', $ids);
    }

    private static function polyshell(string $base64): array
    {
        return ['cartItem' => ['sku' => 'x', 'qty' => 1, 'quote_id' => 'abc', 'product_option' => ['extension_attributes' => [
            'custom_options' => [['option_id' => '1', 'option_value' => 'file', 'extension_attributes' => [
                'file_info' => ['base64_encoded_data' => $base64, 'type' => 'image/png', 'name' => 'a.php'],
            ]]],
        ]]]];
    }

    public function testStyleSmugglerRulesLogOnly(): void
    {
        $matches = $this->matching('graphql', 'POST', '/graphql', [
            'query' => 'query { x }', 'variables' => ['styles' => ['a' => 'b']],
        ]);
        $this->assertSame(['cve-2026-75650-styles-key'], array_column($matches, 'id'));
        $this->assertSame('log', $matches[0]['mode']);
        // An attribute coded "styles" is a legal GraphQL filter: logged, never blocked.
        $filter = $this->matching('graphql', 'POST', '/graphql', [
            'query' => 'query($f: ProductAttributeFilterInput) { products(filter: $f) { items { name } } }',
            'variables' => '{"f":{"styles":{"eq":"12"}}}',
        ]);
        $this->assertSame(['cve-2026-75650-styles-key'], array_column($filter, 'id'));
    }

    public function testStyleSmugglerGadgetBlocks(): void
    {
        $matches = $this->matching('graphql', 'POST', '/graphql', ['query' => '{ x }', 'styles' => ['generatorClass' => 'X']]);
        $gadget = array_values(array_filter($matches, static fn (array $r): bool => $r['id'] === 'cve-2026-75650-styles-gadget'));
        $this->assertSame('block', $gadget[0]['mode'] ?? null);
    }

    public function testPolyshellExtensionRuleSkipsImageNames(): void
    {
        $ids = array_column($this->matching('webapi_rest', 'POST', '/rest/default/V1/guest-carts/abc/items', [
            'cartItem' => ['sku' => 'x', 'qty' => 1, 'product_option' => ['extension_attributes' => ['custom_options' => [[
                'option_id' => '1', 'option_value' => 'file',
                'extension_attributes' => ['file_info' => ['base64_encoded_data' => 'iVBORw0K', 'type' => 'image/png', 'name' => 'logo.png']],
            ]]]]],
        ]), 'id');
        $this->assertNotContains('cve-2026-48356-file-info-ext', $ids);
    }

    public function testPolyshellExtensionRuleBlocksScriptNames(): void
    {
        $matches = $this->matching('webapi_rest', 'POST', '/rest/default/V1/guest-carts/abc/items', self::polyshell('iVBORw0K'));
        $ext = array_values(array_filter($matches, static fn (array $r): bool => $r['id'] === 'cve-2026-48356-file-info-ext'));
        $this->assertSame('block', $ext[0]['mode'] ?? null);
    }

    /**
     * @dataProvider benignProvider
     */
    #[DataProvider('benignProvider')]
    public function testBenignTrafficPasses(string $area, string $method, string $path, array $input): void
    {
        $blocking = array_filter($this->matching($area, $method, $path, $input), static fn (array $r): bool => $r['mode'] === 'block');
        $this->assertSame([], array_column($blocking, 'id'));
    }

    public static function benignProvider(): array
    {
        $wysiwyg = '<p>{{media url="wysiwyg/a.jpg"}}</p>{{widget type="Magento\\Cms\\Block\\Widget\\Block" block_id="3"}}';
        return [
            'integration product save with page builder content' => ['webapi_rest', 'PUT', '/rest/all/V1/products/SKU1', [
                'product' => ['sku' => 'SKU1', 'custom_attributes' => [['attribute_code' => 'description', 'value' => $wysiwyg]]],
            ]],
            'integration cms block save' => ['webapi_rest', 'POST', '/rest/V1/cmsBlock', ['block' => ['content' => $wysiwyg]]],
            'integration async bulk product save' => ['webapi_rest', 'POST', '/rest/default/async/bulk/V1/products', [
                ['product' => ['sku' => 'A', 'custom_attributes' => [['attribute_code' => 'description', 'value' => $wysiwyg]]]],
            ]],
            'checkout address' => ['webapi_rest', 'POST', '/rest/default/V1/guest-carts/abc/shipping-information', [
                'addressInformation' => ['shipping_address' => [
                    'firstname' => 'Seán', 'lastname' => "O'Brien", 'street' => ['Apt {3}', 'Main St'], 'city' => 'Dublin',
                ], 'shipping_method_code' => 'flatrate'],
            ]],
            'rest add to cart' => ['webapi_rest', 'POST', '/rest/default/V1/guest-carts/abc/items', [
                'cartItem' => ['sku' => '24-MB01', 'qty' => 1, 'quote_id' => 'abc'],
            ]],
            'graphql product query' => ['graphql', 'POST', '/graphql', [
                'query' => '{products(filter:{sku:{eq:"var"}}){items{name}}}',
            ]],
            'graphql compact nested braces' => ['graphql', 'GET', '/graphql', [
                'query' => '{cart(cart_id:"x"){items{uid product{name}}}}',
            ]],
            'admin cms widget' => ['adminhtml', 'POST', '/admin/cms/block/save', [
                'content' => '{{widget type="Magento\Cms\Block\Widget\Block" template="widget/static_block/default.phtml" block_id="1"}}',
            ]],
            'storefront search' => ['frontend', 'GET', '/catalogsearch/result', ['q' => "O'Reilly"]],
            'customer address save' => ['frontend', 'POST', '/customer/address/formPost', [
                'firstname' => 'Ann', 'street' => ['1 {Main} St'], 'region_id' => '12',
            ]],
            'home page' => ['frontend', 'GET', '/', []],
            'graphql filter on an attribute coded styles' => ['graphql', 'POST', '/graphql', ['query' => '{products(filter:{styles:{eq:"12"}}){items{name}}}']],
            'integration soap cms block save with directives' => ['webapi_soap', 'POST', '/soap/all', [
                'services' => 'cmsBlockRepositoryV1', 'block' => ['title' => 'Customer service', 'content' => $wysiwyg],
            ]],
            'review with braces' => ['frontend', 'POST', '/review/product/post/id/1', ['detail' => 'Loved it {{ great }} 10/10', 'nickname' => 'Al']],
            'estimate shipping' => ['webapi_rest', 'POST', '/rest/V1/guest-carts/abc/estimate-shipping-methods', [
                'address' => ['country_id' => 'US', 'postcode' => '10001', 'region_id' => 43],
            ]],
            'async customer create without group' => ['webapi_rest', 'POST', '/rest/default/async/V1/customers', [
                'customer' => ['email' => 'a@b.c', 'firstname' => 'a', 'lastname' => 'b'], 'password' => 'x',
            ]],
            'rest sign-up with group (patched route, not this rule)' => ['webapi_rest', 'POST', '/rest/V1/customers', ['customer' => ['email' => 'a@b.c', 'group_id' => 1]]],
            'sign-up with quotes in the name' => ['frontend', 'POST', '/customer/account/createpost', ['email' => 'john@example.com', 'firstname' => '"Johnny"']],
            'review quoting someone' => ['frontend', 'POST', '/review/product/post/id/1', ['detail' => 'He wrote "hi"@ the shop. "Great product" said John@home', 'nickname' => 'Al']],
            'review with curly smiley' => ['frontend', 'POST', '/review/product/post/id/1', ['detail' => 'Love it {{ :) }} {curly}', 'nickname' => 'Al']],
            'paypal transparent response' => ['frontend', 'POST', '/paypal/transparent/response', ['RESULT' => '0', 'PNREF' => 'A10X', 'RESPMSG' => 'Approved', 'SECURETOKEN' => 't']],
        ];
    }

    public function testLargeBase64BodyStillMatchesQuickly(): void
    {
        $start = hrtime(true);
        $matches = $this->matching('webapi_rest', 'POST', '/rest/default/V1/guest-carts/abc/items', self::polyshell(str_repeat('QUFB', 1310720)));
        $elapsedMs = (hrtime(true) - $start) / 1e6;
        $this->assertSame('cve-2026-48356-file-info', $matches[0]['id'] ?? null);
        $this->assertLessThan(1000, $elapsedMs);
    }

    public function testVersionIsTheShippedRulesVersion(): void
    {
        $reader = $this->createMock(Reader::class);
        $reader->method('getModuleDir')->willReturn(dirname(__DIR__, 3) . '/etc');
        $this->assertSame('2026.12.20', (new Bundled($reader, new Json()))->getVersion());
    }

    /**
     * A changed built-in rule must get a higher "rev", or a store's older downloaded copy keeps winning over it.
     */
    public function testChangedRuleBumpsRev(): void
    {
        $fixture = json_decode((string)file_get_contents(__DIR__ . '/_files/bundled-revisions.json'), true);
        $bundled = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/etc/rules/bundled.json'), true);
        foreach ($bundled['rules'] as $rule) {
            $id = $rule['id'];
            $rev = $rule['rev'] ?? 0;
            $this->assertTrue(is_int($rev) && $rev >= 0, "$id: rev must be a non-negative integer");
            $this->assertArrayHasKey($id, $fixture, "$id is new: add it to Test/Unit/Model/_files/bundled-revisions.json");
            unset($rule['rev']);
            $hash = hash('sha256', json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            // The fixture must match the file exactly, so every bump shows in the same commit's fixture diff.
            if ($hash !== $fixture[$id]['hash']) {
                $this->fail($rev > $fixture[$id]['rev']
                    ? "$id changed: update its hash and rev in bundled-revisions.json"
                    : "$id changed: bump its rev, then update its hash and rev in bundled-revisions.json");
            }
            $this->assertSame($fixture[$id]['rev'], $rev, "$id: rev differs from bundled-revisions.json");
        }
    }
}
