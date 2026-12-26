<?php
declare(strict_types=1);

namespace Hevard\Guard\Model;

use Hevard\Guard\Plugin\RequestFilter;
use Magento\Framework\App\Filesystem\DirectoryList;

/**
 * Finds a block by the reference shown on the 403 page, in var/log/hevard_guard.log.
 */
class BlockLookup
{
    public const LOG_FILE = 'hevard_guard.log';
    // shortcut: scans only the newest 64 MB of the current log (rotated files are not read); move blocks to a table if stores need older lookups.
    private const MAX_SCAN = 64 * 1024 * 1024;

    public function __construct(private readonly DirectoryList $directoryList)
    {
    }

    /**
     * Pulls the reference out of whatever the admin pasted ("Forbidden. Blocked by Hevard Guard. Reference: HG-…" works too).
     */
    public static function extractReference(string $input): ?string
    {
        return preg_match(RequestFilter::REF_PATTERN, strtoupper($input), $m) ? $m[0] : null;
    }

    /**
     * @return array{time: string, rule: string, area?: string, method?: string, path?: string, ip?: string, user_agent?: string, ref: string}|null
     */
    public function find(string $ref): ?array
    {
        $file = $this->directoryList->getPath(DirectoryList::LOG) . '/' . self::LOG_FILE;
        $handle = is_readable($file) ? @fopen($file, 'rb') : false;
        if ($handle === false) {
            return null;
        }
        try {
            $size = (int)filesize($file);
            if ($size > self::MAX_SCAN) {
                fseek($handle, $size - self::MAX_SCAN);
                fgets($handle); // skip the partial first line
            }
            $needle = '"ref":"' . $ref . '"';
            while (($line = fgets($handle)) !== false) {
                if (str_contains($line, $needle)) {
                    return self::parse($line);
                }
            }
            return null;
        } finally {
            fclose($handle);
        }
    }

    private static function parse(string $line): ?array
    {
        if (!preg_match('/^\[([^\]]+)\] \S+ blocked (\{.*\}) \[\]$/', rtrim($line), $m)) {
            return null;
        }
        $context = json_decode($m[2], true);
        if (!is_array($context) || !isset($context['rule'], $context['ref'])) {
            return null;
        }
        return ['time' => $m[1]] + $context;
    }
}
