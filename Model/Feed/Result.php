<?php
declare(strict_types=1);

namespace Hevard\Guard\Model\Feed;

/**
 * Outcome of one Updater::run() for the admin, CLI and cron.
 */
class Result
{
    public const OK = 'ok';
    public const ERROR = 'error';
    public const DISABLED = 'disabled';
    public const BUSY = 'busy';

    public function __construct(
        public readonly string $status,
        public readonly string $message
    ) {
    }
}
