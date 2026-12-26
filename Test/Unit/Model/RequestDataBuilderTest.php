<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model;

use Hevard\Guard\Model\RequestDataBuilder;
use Laminas\Stdlib\Parameters;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Phrase;
use Magento\Framework\Webapi\Rest\Request as RestRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RequestDataBuilderTest extends TestCase
{
    /**
     * @dataProvider pathProvider
     */
    #[DataProvider('pathProvider')]
    public function testNormalizePath(string $raw): void
    {
        // Magento's ActionList turns '_' into a class-path separator, so address_file/upload == address/file_upload
        $this->assertSame('customer/address/file/upload', RequestDataBuilder::normalizePath($raw));
    }

    public static function pathProvider(): array
    {
        return [
            ['/Customer/Address_File/Upload/'],
            ['/index.php/customer/address_file/upload'],
            ['//customer//address_file/upload'],
            ['/customer%2Faddress_file%2Fupload'],
            ['/customer/%2561ddress_file/upload'],
            ['\\customer\\address_file\\upload'],
            ['customer/address_file/upload'],
            ['/customer/address/file_upload'],
            ['/Customer/Address/File_Upload/'],
        ];
    }

    public function testNormalizeBareIndexPhp(): void
    {
        $this->assertSame('', RequestDataBuilder::normalizePath('/index.php'));
        $this->assertSame('', RequestDataBuilder::normalizePath('/'));
    }

    /**
     * @dataProvider restStoreCodeProvider
     */
    #[DataProvider('restStoreCodeProvider')]
    public function testNormalizePathStripsRestStoreCode(string $raw, string $expected): void
    {
        $this->assertSame($expected, RequestDataBuilder::normalizePath($raw));
    }

    public static function restStoreCodeProvider(): array
    {
        return [
            ['/rest/V1/guest-carts/abc', 'rest/v1/guest-carts/abc'],
            ['/rest/default/V1/guest-carts/abc', 'rest/v1/guest-carts/abc'],
            ['/rest/all/V1/guest-carts/abc', 'rest/v1/guest-carts/abc'],
            ['/rest/en_us/V1/guest-carts/abc', 'rest/v1/guest-carts/abc'],
            ['/rest/default/async/bulk/V1/products', 'rest/async/bulk/v1/products'],
            ['/rest/async/V1/products', 'rest/async/v1/products'],
            ['/restaurant/default/v1/menu', 'restaurant/default/v1/menu'],
        ];
    }

    public function testContentTypeIsReadWithoutParsingHeaders(): void
    {
        $request = $this->createMock(Http::class);
        $request->method('getPathInfo')->willReturn('/soap/default');
        $request->method('getMethod')->willReturn('POST');
        $request->method('getHeader')->willThrowException(new \InvalidArgumentException('Invalid header value detected'));
        $request->method('getServer')->willReturnMap([['CONTENT_TYPE', null, "text/xml\x7f"]]);
        $request->method('getContent')->willReturn('<sourceData>1</sourceData>');
        $request->method('getQuery')->willReturn(new Parameters());
        $request->method('getPost')->willReturn(new Parameters());
        $data = (new RequestDataBuilder())->build($request, 'webapi_soap', '1.2.3.4');
        $this->assertArrayHasKey('sourcedata', $data->inputKeys());
    }

    public function testSoapCharacterReferencesAreDecoded(): void
    {
        $body = '<firstname>&#123;&#x7b;var x}}</firstname>';
        $data = (new RequestDataBuilder())->build($this->request('text/xml', $body), 'webapi_soap', '1.2.3.4');
        $this->assertContains('<firstname>{{var x}}</firstname>', $data->inputValues());
    }

    public function testGraphqlInlineEscapesAndArgumentNames(): void
    {
        $query = 'mutation { setGuestEmailOnCart(input:{cart_id:"x", email:"{\u{7B}var this}}"}) { cart { email } } '
            . 'foo(input:{styles:"a"}) { id } }';
        $body = (string)json_encode(['query' => $query]);
        $data = (new RequestDataBuilder())->build($this->request('application/json', $body), 'graphql', '1.2.3.4');
        $this->assertNotEmpty(array_filter($data->inputValues(), static fn ($v) => str_contains($v, 'email:"{{var this}}"')));
        foreach (['input', 'cartid', 'email', 'styles'] as $key) {
            $this->assertArrayHasKey($key, $data->inputKeys());
        }
    }

    public function testGraphqlGetQueryArgumentNames(): void
    {
        $request = $this->request('', '', ['query' => '{ products(filter:{sourceData:{eq:"x"}}) { total_count } }']);
        $data = (new RequestDataBuilder())->build($request, 'graphql', '1.2.3.4');
        $this->assertArrayHasKey('sourcedata', $data->inputKeys());
    }

    public function testArgumentNamesOnlyExtractedForGraphql(): void
    {
        $request = $this->request('', '', ['q' => 'note: hello']);
        $data = (new RequestDataBuilder())->build($request, 'frontend', '1.2.3.4');
        $this->assertArrayNotHasKey('note', $data->inputKeys());
    }

    public function testCollectWalksNestedArrays(): void
    {
        $input = RequestDataBuilder::collect(['a' => ['b_c' => 'x', 'n' => 5, 'f' => false, 'list' => ['y']]]);
        foreach (['a', 'bc', 'n', 'f', 'list'] as $key) {
            $this->assertArrayHasKey($key, $input['keys']);
        }
        foreach (['x', '5', 'y'] as $value) {
            $this->assertContains($value, $input['values']);
        }
    }

    public function testCollectDecodesJsonInsideStrings(): void
    {
        $input = RequestDataBuilder::collect(['variables' => '{"input":{"session_config":1}}']);
        $this->assertArrayHasKey('sessionconfig', $input['keys']);
        $this->assertArrayHasKey('variables', $input['keys']);
    }

    public function testCollectDecodesJsonStringWithLeadingWhitespace(): void
    {
        $input = RequestDataBuilder::collect(['variables' => " \n\t{\"sourceData\":1}"]);
        $this->assertArrayHasKey('sourcedata', $input['keys']);
    }

    public function testCollectKeepsNumericValuesAndSkipsBooleansAndNulls(): void
    {
        $input = RequestDataBuilder::collect(['a' => 1, 'b' => 2.5, 'c' => true, 'd' => null, '7' => 'x']);
        $this->assertSame(['1', '2.5', 'x'], $input['values']);
        $this->assertSame(['a' => true, 'b' => true, 'c' => true, 'd' => true], $input['keys']); // int keys are list positions
    }

    public function testJsonStringDecodingDepthIsLimited(): void
    {
        $value = ['l5' => 'deep'];
        for ($level = 4; $level >= 1; $level--) {
            $value = ['l' . $level => json_encode($value)];
        }
        $input = RequestDataBuilder::collect(['l0' => json_encode($value)]);
        // l0 is a raw key; l1..l3 come from 3 decoded string levels; l4 stays an undecoded string value
        foreach (['l0', 'l1', 'l2', 'l3'] as $key) {
            $this->assertArrayHasKey($key, $input['keys']);
        }
        $this->assertArrayNotHasKey('l5', $input['keys']);
    }

    public function testJsonBodyWithUnicodeEscapes(): void
    {
        $request = $this->request('application/json', '{"address":{"sourceData":{"x":"y"}}}');
        $data = (new RequestDataBuilder())->build($request, 'webapi_rest', '1.2.3.4');
        foreach (['sourcedata', 'address', 'x'] as $key) {
            $this->assertArrayHasKey($key, $data->inputKeys());
        }
        $this->assertContains('y', $data->inputValues());
    }

    public function testQueryAndPostParamsIncluded(): void
    {
        $request = $this->request('application/x-www-form-urlencoded', 'firstname=Ann', ['q' => 'hello'], ['firstname' => 'Ann']);
        $data = (new RequestDataBuilder())->build($request, 'frontend', '1.2.3.4');
        $this->assertContains('hello', $data->inputValues());
        $this->assertContains('Ann', $data->inputValues());
        $this->assertArrayHasKey('firstname', $data->inputKeys());
    }

    public function testXmlBodyElementNamesBecomeKeys(): void
    {
        $body = '<soap:Envelope><sourceData>1</sourceData></soap:Envelope>';
        $data = (new RequestDataBuilder())->build($this->request('text/xml', $body), 'webapi_soap', '1.2.3.4');
        $this->assertArrayHasKey('sourcedata', $data->inputKeys());
        $this->assertArrayHasKey('envelope', $data->inputKeys());
        $this->assertContains($body, $data->inputValues());
    }

    public function testInvalidJsonFallsBackToRawValue(): void
    {
        $data = (new RequestDataBuilder())->build($this->request('application/json', '{bad'), 'graphql', '1.2.3.4');
        $this->assertContains('{bad', $data->inputValues());
    }

    public function testUnknownContentTypeBodyIsRawValue(): void
    {
        $data = (new RequestDataBuilder())->build($this->request('text/plain', 'hello {{var x}}'), 'frontend', '1.2.3.4');
        $this->assertContains('hello {{var x}}', $data->inputValues());
    }

    public function testBuildSetsScalarFields(): void
    {
        $request = $this->request('', '', [], [], '/Customer/Account/');
        $data = (new RequestDataBuilder())->build($request, 'frontend', '1.2.3.4');
        $this->assertSame('frontend', $data->area());
        $this->assertSame('POST', $data->method());
        $this->assertSame('customer/account', $data->path());
        $this->assertSame('1.2.3.4', $data->ip());
    }

    public function testBodyNotReadUntilInputIsNeeded(): void
    {
        $request = $this->createMock(Http::class);
        $request->method('getPathInfo')->willReturn('/a');
        $request->method('getMethod')->willReturn('POST');
        $request->expects($this->never())->method('getContent');
        $request->expects($this->never())->method('getQuery');
        $request->expects($this->never())->method('getPost');
        $data = (new RequestDataBuilder())->build($request, 'frontend', '1.2.3.4');
        $this->assertSame('a', $data->path());
    }

    public function testRestRequestReusesMagentoBodyParams(): void
    {
        $request = $this->createMock(RestRequest::class);
        $request->method('getPathInfo')->willReturn('/rest/V1/carts');
        $request->method('getMethod')->willReturn('POST');
        $request->method('getQuery')->willReturn(new Parameters());
        $request->method('getPost')->willReturn(new Parameters());
        $request->method('getBodyParams')->willReturn(['source_data' => 1]);
        $request->expects($this->never())->method('getContent');
        $data = (new RequestDataBuilder())->build($request, 'webapi_rest', '1.2.3.4');
        $this->assertArrayHasKey('sourcedata', $data->inputKeys());
    }

    public function testRestDeserializerErrorFallsBack(): void
    {
        $request = $this->createMock(RestRequest::class);
        $request->method('getPathInfo')->willReturn('/rest/V1/carts');
        $request->method('getMethod')->willReturn('POST');
        $request->method('getQuery')->willReturn(new Parameters());
        $request->method('getPost')->willReturn(new Parameters());
        $request->method('getHeader')->willReturn('application/json');
        $request->method('getServer')->willReturnMap([['CONTENT_TYPE', null, 'application/json']]);
        $request->method('getBodyParams')->willThrowException(new InputException(new Phrase('bad')));
        $request->method('getContent')->willReturn('{"file_info":{"a":1}}');
        $data = (new RequestDataBuilder())->build($request, 'webapi_rest', '1.2.3.4');
        $this->assertArrayHasKey('fileinfo', $data->inputKeys());
    }

    private function request(
        string $contentType,
        string $body,
        array $query = [],
        array $post = [],
        string $path = '/x'
    ): Http&MockObject {
        $request = $this->createMock(Http::class);
        $request->method('getPathInfo')->willReturn($path);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getHeader')->willReturnCallback(
            static fn (string $name) => strtolower($name) === 'content-type' && $contentType !== '' ? $contentType : false
        );
        $request->method('getServer')->willReturnCallback(
            static fn ($name = null, $default = null) => $name === 'CONTENT_TYPE' && $contentType !== '' ? $contentType : $default
        );
        $request->method('getContent')->willReturn($body);
        $request->method('getQuery')->willReturn(new Parameters($query));
        $request->method('getPost')->willReturn(new Parameters($post));
        return $request;
    }
}
