<?php
declare(strict_types=1);

namespace Hevard\Guard\Model\RuleSource;

use Hevard\Guard\Api\RuleSourceInterface;
use Hevard\Guard\Model\RequestDataBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Custom rules from the admin dynamic rows (hevard_guard/rules/custom).
 */
class Config implements RuleSourceInterface
{
    public const XML_PATH = 'hevard_guard/rules/custom';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Json $json
    ) {
    }

    public function getCacheKey(): string
    {
        return (string)$this->scopeConfig->getValue(self::XML_PATH);
    }

    public function getRules(): array
    {
        $raw = $this->getCacheKey();
        if ($raw === '') {
            return [];
        }
        try {
            $rows = $this->json->unserialize($raw);
        } catch (\InvalidArgumentException $e) {
            return [];
        }

        $rules = [];
        foreach ((array)$rows as $rowId => $row) {
            if (!is_array($row)) {
                continue;
            }
            $conditions = self::conditions($row);
            if ($conditions === []) {
                continue;
            }
            $rules[] = [
                'schema' => 1,
                'id' => 'custom-' . $rowId,
                'title' => trim((string)($row['name'] ?? '')),
                'source' => 'custom',
                'areas' => [],
                'methods' => [],
                'conditions' => $conditions,
                'mode' => trim((string)($row['mode'] ?? '')) ?: 'block',
            ];
        }
        return $rules;
    }

    /**
     * Admin row (path / ip / input_key / input_pattern) → schema conditions. Shared with the save validator.
     */
    public static function conditions(array $row): array
    {
        $conditions = [];
        $path = trim((string)($row['path'] ?? ''));
        if ($path !== '') {
            $conditions[] = ['target' => 'path', 'op' => 'prefix', 'value' => RequestDataBuilder::normalizePath($path)];
        }
        $ips = preg_split('/[\s,]+/', trim((string)($row['ip'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($ips !== []) {
            $conditions[] = ['target' => 'ip', 'op' => 'cidr', 'value' => $ips];
        }
        $keys = array_values(array_filter(array_map('trim', explode(',', (string)($row['input_key'] ?? '')))));
        if ($keys !== []) {
            $conditions[] = ['target' => 'input.keys', 'op' => 'equals', 'value' => $keys];
        }
        $pattern = trim((string)($row['input_pattern'] ?? ''));
        if ($pattern !== '') {
            $conditions[] = ['target' => 'input.values', 'op' => 'regex', 'value' => self::wrapPattern($pattern)];
        }
        return $conditions;
    }

    public static function wrapPattern(string $pattern): string
    {
        return '~' . str_replace('~', '\~', $pattern) . '~i';
    }
}
