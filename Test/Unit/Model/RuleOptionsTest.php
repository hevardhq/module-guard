<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model;

use Hevard\Guard\Model\Config\Source\BundledRules;
use Hevard\Guard\Model\RuleSource\Bundled;
use Hevard\Guard\Model\RuleSource\Feed;
use PHPUnit\Framework\TestCase;

class RuleOptionsTest extends TestCase
{
    public function testListsFeedRulesOverBundled(): void
    {
        $bundled = $this->createMock(Bundled::class);
        $bundled->method('getRules')->willReturn([['id' => 'a', 'title' => 'A'], ['id' => 'b', 'title' => 'B']]);
        $feed = $this->createMock(Feed::class);
        $feed->method('getRules')->willReturn([['id' => 'b', 'title' => 'B2'], ['id' => 'c', 'title' => 'C']]);
        $this->assertSame(
            [
                ['value' => 'a', 'label' => 'a — A'],
                ['value' => 'b', 'label' => 'b — B2 (update)'],
                ['value' => 'c', 'label' => 'c — C (update)'],
            ],
            (new BundledRules($bundled, $feed))->toOptionArray()
        );
    }
}
