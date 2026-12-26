<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model\Feed;

use Hevard\Guard\Model\Feed\State;
use Hevard\Guard\Model\Feed\SystemMessage;
use Magento\Framework\Escaper;
use Magento\Framework\Notification\MessageInterface;
use PHPUnit\Framework\TestCase;

class SystemMessageTest extends TestCase
{
    private function message(array $messages, array $dismissed = []): SystemMessage
    {
        $state = $this->createMock(State::class);
        $state->method('load')->willReturn(['messages' => $messages, 'dismissed' => $dismissed]);
        return new SystemMessage($state, new Escaper());
    }

    public function testShowsFirstCriticalNotDismissed(): void
    {
        $message = $this->message([
            ['id' => 'i1', 'level' => 'info', 'text' => 'info', 'url' => null],
            ['id' => 'c1', 'level' => 'critical', 'text' => 'first', 'url' => null],
            ['id' => 'c2', 'level' => 'critical', 'text' => 'second', 'url' => 'https://h.test/c2'],
        ], ['c1']);
        $this->assertTrue($message->isDisplayed());
        $this->assertSame('hevard_guard_feed_c2', $message->getIdentity());
        $this->assertSame(MessageInterface::SEVERITY_CRITICAL, $message->getSeverity());
        $this->assertStringContainsString('second', $message->getText());
        $this->assertStringContainsString('href="https://h.test/c2"', $message->getText());
    }

    public function testHiddenWhenDismissed(): void
    {
        $this->assertFalse($this->message([['id' => 'c1', 'level' => 'critical', 'text' => 'x', 'url' => null]], ['c1'])->isDisplayed());
        $this->assertFalse($this->message([['id' => 'i1', 'level' => 'warning', 'text' => 'x', 'url' => null]])->isDisplayed());
    }

    public function testEscapesText(): void
    {
        $text = $this->message([['id' => 'c1', 'level' => 'critical', 'text' => '<script>x</script>', 'url' => null]])->getText();
        $this->assertStringNotContainsString('<script>', $text);
        $this->assertStringContainsString('&lt;script&gt;', $text);
    }
}
