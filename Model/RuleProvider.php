<?php
declare(strict_types=1);

namespace Hevard\Guard\Model;

use Hevard\Guard\Api\RuleSourceInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Psr\Log\LoggerInterface;

/**
 * Merges rule sources, applies admin overrides and serves the compiled set from an OPcache-friendly PHP file.
 */
class RuleProvider
{
    public const SCHEMA_VERSION = 1;
    public const XML_PATH_LOG_ONLY = 'hevard_guard/rules/log_only';
    public const XML_PATH_DISABLED = 'hevard_guard/rules/disabled';
    private const CACHE_DIR = 'hevard_guard';

    private ?array $compiled = null;

    /**
     * @param RuleSourceInterface[] $sources
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger,
        private readonly RuleCompiler $compiler,
        private readonly DirectoryList $directoryList,
        private readonly array $sources = []
    ) {
    }

    /**
     * @return array{rules: list<array>, input: bool}
     */
    public function select(string $area, string $method): array
    {
        return $this->compiler->select($this->compiled ??= $this->loadCompiled(), $area, $method);
    }

    /**
     * Merged schema rules after the schema check and admin overrides (not compiled).
     */
    public function getActiveRules(): array
    {
        $logOnly = $this->idSet(self::XML_PATH_LOG_ONLY);
        $disabled = $this->idSet(self::XML_PATH_DISABLED);
        $skipped = [];
        $byId = self::resolve(array_map(static fn (RuleSourceInterface $s): array => $s->getRules(), array_values($this->sources)), $skipped);
        foreach ($skipped as $id) {
            $this->logger->info('Hevard_Guard skipped rule with newer schema', ['rule' => $id]);
        }
        $rules = [];
        foreach ($byId as $id => $rule) {
            // The source's own "off" (the feed kill switch) wins over the owner's log-only list.
            if (($rule['mode'] ?? 'block') === 'off' || isset($disabled[$id])) {
                continue;
            }
            if (isset($logOnly[$id])) {
                $rule['mode'] = 'log';
            }
            $rules[] = $rule;
        }
        return $rules;
    }

    /**
     * The copy of each rule id in effect: the higher "rev" wins (missing = 0), a tie goes to the later source
     * (bundled, then feed, then custom). Newer-schema rules never win; their ids are added to $skipped.
     *
     * @param list<list<array>> $lists rule lists in source order
     * @return array<string, array>
     */
    public static function resolve(array $lists, array &$skipped = []): array
    {
        $byId = [];
        foreach ($lists as $rules) {
            foreach ($rules as $rule) {
                $id = (string)($rule['id'] ?? '');
                if ((int)($rule['schema'] ?? 0) > self::SCHEMA_VERSION) {
                    $skipped[] = $id;
                    continue;
                }
                if (!isset($byId[$id]) || (int)($rule['rev'] ?? 0) >= (int)($byId[$id]['rev'] ?? 0)) {
                    $byId[$id] = $rule;
                }
            }
        }
        return $byId;
    }

    private function loadCompiled(): array
    {
        $dir = $this->directoryList->getPath(DirectoryList::VAR_DIR) . '/' . self::CACHE_DIR;
        $path = $dir . '/rules_' . $this->cacheKey() . '.php';
        if (is_file($path)) {
            $compiled = @include $path;
            if (is_array($compiled)) {
                return $compiled;
            }
        }

        $compiled = $this->compiler->compile($this->getActiveRules());
        foreach ($compiled['dropped'] as $id) {
            $this->logger->warning('Hevard_Guard dropped invalid rule', ['rule' => $id]);
        }
        $this->write($dir, $path, $compiled);
        return $compiled;
    }

    private function cacheKey(): string
    {
        $parts = [
            self::SCHEMA_VERSION,
            RuleCompiler::FORMAT,
            (string)$this->scopeConfig->getValue(self::XML_PATH_LOG_ONLY),
            (string)$this->scopeConfig->getValue(self::XML_PATH_DISABLED),
        ];
        foreach ($this->sources as $name => $source) {
            $parts[] = $name . '=' . $source->getCacheKey();
        }
        return hash('xxh128', implode("\0", $parts));
    }

    private function write(string $dir, string $path, array $compiled): void
    {
        $tmp = $path . '.' . getmypid() . '.tmp';
        $ok = (is_dir($dir) || @mkdir($dir, 0777, true))
            && @file_put_contents($tmp, '<?php return ' . var_export($compiled, true) . ";\n") !== false
            && @rename($tmp, $path);
        if (!$ok) {
            @unlink($tmp);
            // shortcut: logs once per request while var/ is unwritable; Magento itself is broken then anyway.
            $this->logger->warning('Hevard_Guard could not write compiled rules, using in-memory copy', ['path' => $path]);
            return;
        }
        // Only stale files: servers sharing var/ can have different keys, and must not delete each other's live file.
        $staleBefore = time() - 3600;
        foreach (glob($dir . '/rules_*.php') ?: [] as $old) {
            if ($old !== $path && (int)@filemtime($old) < $staleBefore) {
                @unlink($old);
            }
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
}
