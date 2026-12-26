<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model\RuleSource;

use Hevard\Guard\Model\Feed\State;
use Hevard\Guard\Model\RuleSource\Feed;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\TestCase;

class FeedTest extends TestCase
{
    private function feed(array $bundle, ?string $installed = 'abc'): Feed
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->with(State::XML_PATH_INSTALLED)->willReturn($installed);
        $state = $this->createMock(State::class);
        $state->method('bundle')->willReturn($bundle);
        return new Feed($scopeConfig, $state);
    }

    public function testServesBundleWithFeedSource(): void
    {
        $rules = $this->feed(['version' => 'v1', 'sha256' => 'abc', 'rules' => [['id' => 'f1', 'source' => 'x']]])->getRules();
        $this->assertSame([['source' => 'feed', 'id' => 'f1']], $rules);
    }

    public function testCacheKeyIsInstalledHash(): void
    {
        $this->assertSame('abc', $this->feed([])->getCacheKey());
        $this->assertSame('', $this->feed([], null)->getCacheKey());
    }

    public function testMissingBundleFlagServesNothing(): void
    {
        $this->assertSame([], $this->feed(['version' => null, 'sha256' => null, 'rules' => []])->getRules());
    }
}
