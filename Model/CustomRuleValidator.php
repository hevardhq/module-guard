<?php
declare(strict_types=1);

namespace Hevard\Guard\Model;

use Hevard\Guard\Model\RuleSource\Config;

/**
 * Checks admin custom-rule rows before they are saved.
 */
class CustomRuleValidator
{
    private const MODES = ['block', 'log', 'off'];

    /**
     * @param array $rows dynamic rows keyed by row id
     * @return string[] error messages; empty when every row is valid
     */
    public function validate(array $rows): array
    {
        $errors = [];
        foreach ($rows as $rowId => $row) {
            if (!is_array($row)) {
                continue;
            }
            $label = trim((string)($row['name'] ?? '')) ?: (string)$rowId;

            if (Config::conditions($row) === []) {
                $errors[] = sprintf('Rule "%s" needs at least one of path, IP, input key, input pattern.', $label);
                continue;
            }
            $pattern = trim((string)($row['input_pattern'] ?? ''));
            if ($pattern !== '' && @preg_match(Config::wrapPattern($pattern), '') === false) {
                $errors[] = sprintf('Rule "%s": input pattern is not a valid regular expression.', $label);
            }
            foreach (preg_split('/[\s,]+/', trim((string)($row['ip'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ip) {
                if (!Cidr::isValid($ip)) {
                    $errors[] = sprintf('Rule "%s": "%s" is not a valid IP or CIDR range.', $label, $ip);
                }
            }
            $mode = trim((string)($row['mode'] ?? ''));
            if ($mode !== '' && !in_array($mode, self::MODES, true)) {
                $errors[] = sprintf('Rule "%s": unknown mode "%s".', $label, $mode);
            }
        }
        return $errors;
    }
}
