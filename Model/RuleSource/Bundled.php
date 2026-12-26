<?php
declare(strict_types=1);

namespace Hevard\Guard\Model\RuleSource;

use Hevard\Guard\Api\RuleSourceInterface;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\Dir\Reader;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Known-vulnerability rules shipped with the module in etc/rules/bundled.json.
 */
class Bundled implements RuleSourceInterface
{
    public function __construct(
        private readonly Reader $moduleReader,
        private readonly Json $json
    ) {
    }

    public function getCacheKey(): string
    {
        $file = $this->file();
        return $file . ':' . (string)@filemtime($file);
    }

    public function getVersion(): string
    {
        return (string)($this->data()['rules_version'] ?? '');
    }

    public function getRules(): array
    {
        $data = $this->data();
        $rules = [];
        foreach ((array)($data['rules'] ?? []) as $rule) {
            if (is_array($rule)) {
                $rules[] = ['source' => 'bundled'] + $rule;
            }
        }
        return $rules;
    }

    private function data(): array
    {
        return (array)$this->json->unserialize((string)file_get_contents($this->file()));
    }

    private function file(): string
    {
        return $this->moduleReader->getModuleDir(Dir::MODULE_ETC_DIR, 'Hevard_Guard') . '/rules/bundled.json';
    }
}
