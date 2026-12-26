<?php
declare(strict_types=1);

namespace Hevard\Guard\Model\Feed;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\FlagManager;

/**
 * Feed state and the installed bundle, in Magento's flag table. The bundle hash also goes to config,
 * so the rule cache key needs no database read per request.
 */
class State
{
    public const FLAG = 'hevard_guard_feed';
    public const BUNDLE_FLAG = 'hevard_guard_feed_bundle';
    public const XML_PATH_INSTALLED = 'hevard_guard/feed/installed';

    private const DEFAULTS = [
        'install_id' => null,
        'last_check' => null,
        'last_success' => null,
        'last_error' => null,
        'license' => null,
        'issued_at' => null,
        'messages' => [],
        'dismissed' => [],
        'changed_overrides' => [],
        'key_hash' => null,
    ];

    public function __construct(
        private readonly FlagManager $flagManager,
        private readonly WriterInterface $writer,
        private readonly TypeListInterface $cacheTypeList
    ) {
    }

    public function load(): array
    {
        $data = $this->flagManager->getFlagData(self::FLAG);
        return (is_array($data) ? $data : []) + self::DEFAULTS;
    }

    public function save(array $state): void
    {
        $this->flagManager->saveFlag(self::FLAG, $state);
    }

    /**
     * @return array{version: ?string, sha256: ?string, rules: list<array>}
     */
    public function bundle(): array
    {
        $data = $this->flagManager->getFlagData(self::BUNDLE_FLAG);
        if (!is_array($data) || !is_string($data['version'] ?? null) || !is_array($data['rules'] ?? null)) {
            return ['version' => null, 'sha256' => null, 'rules' => []];
        }
        return ['version' => $data['version'], 'sha256' => (string)($data['sha256'] ?? ''), 'rules' => array_values($data['rules'])];
    }

    public function installBundle(string $version, string $sha256, array $rules): void
    {
        $this->flagManager->saveFlag(self::BUNDLE_FLAG, ['version' => $version, 'sha256' => $sha256, 'rules' => $rules]);
        // The feed source's cache key: every web node recompiles once on its next request. The random suffix moves
        // the key even when the same bundle is installed again (e.g. after a DB restore lost the flag).
        $this->writer->save(self::XML_PATH_INSTALLED, $sha256 . ':' . bin2hex(random_bytes(4)));
        $this->cacheTypeList->cleanType('config');
    }
}
