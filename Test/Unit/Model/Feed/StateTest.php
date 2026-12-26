<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model\Feed;

use Hevard\Guard\Model\Feed\State;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\FlagManager;
use PHPUnit\Framework\TestCase;

class StateTest extends TestCase
{
    use InMemoryFlags;

    public function testLoadDefaults(): void
    {
        $state = new State($this->flagManager(), $this->createMock(WriterInterface::class), $this->createMock(TypeListInterface::class));
        $loaded = $state->load();
        $this->assertNull($loaded['install_id']);
        $this->assertArrayNotHasKey('failures', $loaded);
        $this->assertArrayNotHasKey('next_check', $loaded);
        $this->assertNull($loaded['license']);
        $this->assertSame([], $loaded['messages']);
        $this->assertSame([], $loaded['changed_overrides']);
    }

    public function testSaveThenLoad(): void
    {
        $state = new State($this->flagManager(), $this->createMock(WriterInterface::class), $this->createMock(TypeListInterface::class));
        $state->save(['install_id' => 'abc'] + $state->load());
        $this->assertSame('abc', $state->load()['install_id']);
    }

    public function testBundleDefaultsWhenFlagMalformed(): void
    {
        $this->flags[State::BUNDLE_FLAG] = 'x';
        $state = new State($this->flagManager(), $this->createMock(WriterInterface::class), $this->createMock(TypeListInterface::class));
        $this->assertSame(['version' => null, 'sha256' => null, 'rules' => []], $state->bundle());
    }

    public function testInstallBundleWritesOnlyInstalledPath(): void
    {
        $written = [];
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->exactly(2))->method('save')->willReturnCallback(function (string $path, $value) use (&$written): void {
            $written[] = [$path, $value];
        });
        $types = $this->createMock(TypeListInterface::class);
        $types->expects($this->exactly(2))->method('cleanType')->with('config');
        $state = new State($this->flagManager(), $writer, $types);
        $state->installBundle('v1', str_repeat('a', 64), [['id' => 'r1']]);
        $this->assertSame(['version' => 'v1', 'sha256' => str_repeat('a', 64), 'rules' => [['id' => 'r1']]], $state->bundle());
        // Reinstalling the same bundle (e.g. after a DB restore lost the flag) must still move the rule cache key,
        // or a node that compiled an empty feed under the old key keeps it.
        $state->installBundle('v1', str_repeat('a', 64), [['id' => 'r1']]);
        $this->assertSame([State::XML_PATH_INSTALLED, State::XML_PATH_INSTALLED], array_column($written, 0));
        $this->assertStringStartsWith(str_repeat('a', 64) . ':', $written[0][1]);
        $this->assertNotSame($written[0][1], $written[1][1]);
    }
}
