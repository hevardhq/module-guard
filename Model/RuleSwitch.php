<?php
declare(strict_types=1);

namespace Hevard\Guard\Model;

use Hevard\Guard\Model\RuleSource\Bundled;
use Hevard\Guard\Model\RuleSource\Config as CustomSource;
use Hevard\Guard\Model\RuleSource\Feed;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Describes a rule by id and switches it to log only or off, through the same settings the admin config page uses.
 */
class RuleSwitch
{
    public const MODES = ['log', 'off'];

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WriterInterface $writer,
        private readonly TypeListInterface $cacheTypeList,
        private readonly Bundled $bundled,
        private readonly Feed $feed,
        private readonly Json $json
    ) {
    }

    /**
     * @return array{id: string, title: string, source: string, mode: string}|null null when the rule no longer exists
     */
    public function describe(string $id): ?array
    {
        $rowId = $this->customRowId($id);
        if ($rowId !== null) {
            $row = $this->customRows()[$rowId] ?? null;
            if (!is_array($row)) {
                return null;
            }
            $mode = trim((string)($row['mode'] ?? '')) ?: 'block';
            return ['id' => $id, 'title' => (string)($row['name'] ?? ''), 'source' => 'custom', 'mode' => $mode];
        }
        // The same copy the store runs: higher rev, else the update copy.
        $rule = RuleProvider::resolve([$this->bundled->getRules(), $this->feed->getRules()])[$id] ?? null;
        if ($rule === null) {
            return null;
        }
        $mode = match (true) {
            ($rule['mode'] ?? null) === 'off' => 'off',
            isset($this->idSet(RuleProvider::XML_PATH_DISABLED)[$id]) => 'off',
            isset($this->idSet(RuleProvider::XML_PATH_LOG_ONLY)[$id]) => 'log',
            default => (string)($rule['mode'] ?? 'block'),
        };
        $source = ($rule['source'] ?? '') === 'feed' ? 'feed' : 'bundled';
        return ['id' => $id, 'title' => (string)($rule['title'] ?? ''), 'source' => $source, 'mode' => $mode];
    }

    /**
     * @param string $mode one of self::MODES
     */
    public function apply(string $id, string $mode): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException('Unsupported mode: ' . $mode);
        }
        $rule = $this->describe($id) ?? throw new \InvalidArgumentException('Unknown rule: ' . $id);

        if ($rule['source'] === 'custom') {
            $rows = $this->customRows();
            $rows[$this->customRowId($id)]['mode'] = $mode;
            $this->writer->save(CustomSource::XML_PATH, $this->json->serialize($rows));
        } elseif ($mode === 'off') {
            $this->writeIdSet(RuleProvider::XML_PATH_DISABLED, $this->idSet(RuleProvider::XML_PATH_DISABLED) + [$id => true]);
        } else {
            $this->writeIdSet(RuleProvider::XML_PATH_LOG_ONLY, $this->idSet(RuleProvider::XML_PATH_LOG_ONLY) + [$id => true]);
            $disabled = $this->idSet(RuleProvider::XML_PATH_DISABLED);
            if (isset($disabled[$id])) {
                unset($disabled[$id]);
                $this->writeIdSet(RuleProvider::XML_PATH_DISABLED, $disabled);
            }
        }
        // The rule cache key is built from config, so the new compiled file follows on the next request.
        $this->cacheTypeList->cleanType('config');
    }

    private function customRowId(string $id): ?string
    {
        return str_starts_with($id, 'custom-') ? substr($id, 7) : null;
    }

    private function customRows(): array
    {
        $raw = (string)$this->scopeConfig->getValue(CustomSource::XML_PATH);
        try {
            return $raw === '' ? [] : (array)$this->json->unserialize($raw);
        } catch (\InvalidArgumentException $e) {
            return [];
        }
    }

    /**
     * @return array<string, true>
     */
    private function idSet(string $path): array
    {
        $ids = array_filter(array_map('trim', explode(',', (string)$this->scopeConfig->getValue($path))));
        return array_fill_keys($ids, true);
    }

    private function writeIdSet(string $path, array $set): void
    {
        $this->writer->save($path, implode(',', array_keys($set)));
    }
}
