<?php
declare(strict_types=1);

namespace Hevard\Guard\Console\Command;

use Hevard\Guard\Model\Feed\Result;
use Hevard\Guard\Model\Feed\Status;
use Hevard\Guard\Model\Feed\Updater;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento hevard:guard:update — check in with the Hevard update server now and print the status.
 */
class Update extends Command
{
    public function __construct(
        private readonly Updater $updater,
        private readonly Status $status
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('hevard:guard:update')
            ->setDescription('Check for Hevard Guard rule updates now and show the plan and license status');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->updater->run();
        $output->writeln($result->message);
        $summary = $this->status->summary();
        $lines = [
            'Protection' => $summary['protected'] ? sprintf('Protected (%d rules active)', $summary['active_rules']) : 'Off',
            'Plan' => $summary['plan'],
            'License' => $summary['license'],
            'Rules' => $summary['rules'],
            'Last check' => $summary['last_check'],
            'Last error' => $summary['last_error'],
            'Updated since you changed them' => implode(', ', $summary['changed_overrides']) ?: null,
        ];
        foreach ($lines as $label => $value) {
            if ($value !== null) {
                $output->writeln(sprintf('%s: %s', $label, $value));
            }
        }
        foreach ($summary['messages'] as $message) {
            $output->writeln(sprintf('[%s] %s%s', $message['level'], $message['text'], $message['url'] ? ' ' . $message['url'] : ''));
        }
        return in_array($result->status, [Result::OK, Result::DISABLED], true) ? Command::SUCCESS : Command::FAILURE;
    }
}
