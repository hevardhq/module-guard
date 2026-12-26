<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model\Feed;

use Hevard\Guard\Model\Feed\FeedException;
use Hevard\Guard\Model\Feed\Http;
use Magento\Framework\App\ProductMetadataInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HttpTest extends TestCase
{
    /**
     * @dataProvider urls
     */
    #[DataProvider('urls')]
    public function testAllowedUrl(string $url, bool $allowed): void
    {
        $this->assertSame($allowed, Http::allowedUrl($url));
    }

    public static function urls(): array
    {
        return [
            ['https://x.test/', true],
            ['https://feed.hevard.example/v1/check', true],
            ['http://127.0.0.1:8765/', true],
            ['http://localhost/', true],
            ['http://[::1]/', true],
            ['http://example.com/', false],
            ['http://127.0.0.1.evil.example/', false],
            ['ftp://x/', false],
            ['https:///nohost', false],
            ['javascript:alert(1)', false],
            ['', false],
        ];
    }

    public function testDisallowedUrlThrowsBeforeAnyTransfer(): void
    {
        $this->expectException(FeedException::class);
        (new Http($this->createMock(ProductMetadataInterface::class)))->request('GET', 'http://example.com/', null, 10);
    }
}
