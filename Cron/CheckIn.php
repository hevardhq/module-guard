<?php
declare(strict_types=1);

namespace Hevard\Guard\Cron;

use Hevard\Guard\Model\Feed\State;
use Hevard\Guard\Model\Feed\Updater;

/**
 * Runs every minute (etc/crontab.xml), checks in once an hour at the store's own minute, so stores don't all
 * reach the update server together.
 */
class CheckIn
{
    public function __construct(private readonly Updater $updater, private readonly State $state)
    {
    }

    public function execute(): void
    {
        if (self::isDue(time(), $this->state->load())) {
            $this->updater->run();
        }
    }

    /**
     * Whether the store's minute has come since the last check. A late cron run still checks in, and
     * "not equal" instead of "later" keeps checks going after a wrong clock is set back.
     */
    public static function isDue(int $now, array $state): bool
    {
        if ($state['last_check'] === null) {
            return true;
        }
        $offset = crc32((string)$state['install_id']) % 60 * 60;
        return intdiv($now - $offset, 3600) !== intdiv($state['last_check'] - $offset, 3600);
    }
}
