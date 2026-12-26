<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model;

use Hevard\Guard\Model\BlockLookup;
use Magento\Framework\App\Filesystem\DirectoryList;
use PHPUnit\Framework\TestCase;

class BlockLookupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/hevard_guard_lookup_' . getmypid();
        @mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/' . BlockLookup::LOG_FILE);
        @rmdir($this->dir);
    }

    private function lookup(): BlockLookup
    {
        $dl = $this->createMock(DirectoryList::class);
        $dl->method('getPath')->with(DirectoryList::LOG)->willReturn($this->dir);
        return new BlockLookup($dl);
    }

    public function testExtractReference(): void
    {
        $this->assertSame('HG-7K2P9XAB', BlockLookup::extractReference('Forbidden. Blocked by Hevard Guard. Reference: hg-7k2p9xab '));
        $this->assertNull(BlockLookup::extractReference('HG-7K2P9XA')); // too short
        $this->assertNull(BlockLookup::extractReference('HG-7K2P9XIL')); // I and L are not in the alphabet
        $this->assertNull(BlockLookup::extractReference(''));
    }

    public function testFindsTheBlockLine(): void
    {
        file_put_contents($this->dir . '/' . BlockLookup::LOG_FILE, implode("\n", [
            '[2026-12-18T01:00:00.000000+00:00] hevard_guard.INFO: logged {"rule":"generic-sqli-tautology","mode":"log","area":"frontend","method":"GET","path":"a","ip":"1.1.1.1","user_agent":"x"} []',
            '[2026-12-18T02:00:00.000000+00:00] hevard_guard.INFO: blocked {"rule":"generic-xss-script-tag","mode":"block","area":"frontend","method":"GET","path":"catalogsearch/result","ip":"203.0.113.5","user_agent":"UA {with} braces","ref":"HG-7K2P9XAB"} []',
            '[2026-12-18T03:00:00.000000+00:00] hevard_guard.INFO: blocked {"rule":"other","mode":"block","area":"frontend","method":"GET","path":"b","ip":"1.1.1.1","user_agent":"x","ref":"HG-0000AAAA"} []',
        ]) . "\n");

        $found = $this->lookup()->find('HG-7K2P9XAB');
        $this->assertSame('2026-12-18T02:00:00.000000+00:00', $found['time']);
        $this->assertSame('generic-xss-script-tag', $found['rule']);
        $this->assertSame('catalogsearch/result', $found['path']);
        $this->assertSame('UA {with} braces', $found['user_agent']);
        $this->assertNull($this->lookup()->find('HG-ZZZZZZZZ'));
    }

    public function testMissingLogIsNotAnError(): void
    {
        $this->assertNull($this->lookup()->find('HG-7K2P9XAB'));
    }
}
