<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Observer;

use Hevard\Guard\Model\Feed\Result;
use Hevard\Guard\Model\Feed\State;
use Hevard\Guard\Model\Feed\Updater;
use Hevard\Guard\Observer\CheckInOnSave;
use Hevard\Guard\Plugin\RequestFilter;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\TestCase;

class CheckInOnSaveTest extends TestCase
{
    private function observer(array $changedPaths): Observer
    {
        return new Observer(['event' => new Event(['changed_paths' => $changedPaths])]);
    }

    private ?string $sentKeyHash = null;
    private ?string $currentKey = 'HGK-1';

    private function subject(Updater $updater, ManagerInterface $messages, bool $enabled = true): CheckInOnSave
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->with(RequestFilter::XML_PATH_ENABLED)->willReturn($enabled);
        $updater->method('licenseKey')->willReturn($this->currentKey);
        $state = $this->createMock(State::class);
        $state->method('load')->willReturn(['key_hash' => $this->sentKeyHash]);
        return new CheckInOnSave($updater, $messages, $scopeConfig, $state);
    }

    public function testSkipsWhenSameKeyIsSavedAgain(): void
    {
        // Magento lists an obscure field as changed on every save once it holds a value.
        $this->sentKeyHash = hash('sha256', 'HGK-1');
        $updater = $this->createMock(Updater::class);
        $updater->expects($this->never())->method('run');
        $this->subject($updater, $this->createMock(ManagerInterface::class))
            ->execute($this->observer([Updater::XML_PATH_KEY]));
    }

    public function testSkipsFirstSaveWithoutKeyOnNeverCheckedStore(): void
    {
        $this->currentKey = null;
        $updater = $this->createMock(Updater::class);
        $updater->expects($this->never())->method('run');
        $this->subject($updater, $this->createMock(ManagerInterface::class))
            ->execute($this->observer([Updater::XML_PATH_KEY]));
    }

    public function testRunsWhenKeyRemoved(): void
    {
        $this->sentKeyHash = hash('sha256', 'HGK-1');
        $this->currentKey = null;
        $updater = $this->createMock(Updater::class);
        $updater->expects($this->once())->method('run')->willReturn(new Result(Result::OK, 'Checked.'));
        $this->subject($updater, $this->createMock(ManagerInterface::class))
            ->execute($this->observer([]));
    }

    public function testKeyChangeIgnoredWhileModuleOff(): void
    {
        $updater = $this->createMock(Updater::class);
        $updater->expects($this->never())->method('run');
        $this->subject($updater, $this->createMock(ManagerInterface::class), false)
            ->execute($this->observer([Updater::XML_PATH_KEY]));
    }

    public function testRunsWhenKeyChanged(): void
    {
        $updater = $this->createMock(Updater::class);
        $updater->expects($this->once())->method('run')->willReturn(new Result(Result::OK, 'Checked.'));
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addSuccessMessage')->with('Checked.');
        $this->subject($updater, $messages)->execute($this->observer([Updater::XML_PATH_KEY]));
    }

    public function testRunsWhenModuleTurnedOn(): void
    {
        $updater = $this->createMock(Updater::class);
        $updater->expects($this->once())->method('run')->willReturn(new Result(Result::ERROR, 'Could not reach x'));
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage')->with('Could not reach x');
        $this->subject($updater, $messages)->execute($this->observer([RequestFilter::XML_PATH_ENABLED]));
    }

    public function testSkipsWhenModuleTurnedOff(): void
    {
        $updater = $this->createMock(Updater::class);
        $updater->expects($this->never())->method('run');
        $this->subject($updater, $this->createMock(ManagerInterface::class), false)
            ->execute($this->observer([RequestFilter::XML_PATH_ENABLED]));
    }

    public function testSkipsUnrelatedPaths(): void
    {
        $this->sentKeyHash = hash('sha256', 'HGK-1');
        $updater = $this->createMock(Updater::class);
        $updater->expects($this->never())->method('run');
        $this->subject($updater, $this->createMock(ManagerInterface::class))
            ->execute($this->observer(['hevard_guard/rules/log_only']));
    }

    public function testSaveSurvivesThrowable(): void
    {
        $updater = $this->createMock(Updater::class);
        $updater->method('run')->willThrowException(new \RuntimeException('db gone'));
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage');
        $this->subject($updater, $messages)->execute($this->observer([Updater::XML_PATH_KEY]));
    }
}
