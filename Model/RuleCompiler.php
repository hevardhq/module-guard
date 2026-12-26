<?php
declare(strict_types=1);

namespace Hevard\Guard\Model;

/**
 * Turns schema rules into normalised, indexed plain data (safe to var_export into an OPcache'd file).
 */
final class RuleCompiler
{
    public const AREAS = ['frontend', 'adminhtml', 'webapi_rest', 'webapi_soap', 'graphql'];
    public const METHODS = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'OPTIONS'];
    /** Bump when the compiled output's shape changes (part of the compiled-file cache key). */
    public const FORMAT = 3;

    /** Allowed ops per target; also the evaluation order (cheapest first). */
    private const OPS = [
        'path' => ['equals', 'prefix', 'contains', 'regex'],
        'ip' => ['cidr'],
        'input.keys' => ['equals'],
        'input.values' => ['equals', 'prefix', 'contains', 'regex'],
    ];

    /**
     * @return array{rules: list<array>, index: array<string, array<string, array{ids: int[], input: bool}>>, dropped: string[]}
     */
    public function compile(array $rules): array
    {
        $compiled = [];
        $dropped = [];
        foreach ($rules as $rule) {
            $result = is_array($rule) ? $this->compileRule($rule) : null;
            if ($result === null) {
                $dropped[] = (string)(is_array($rule) ? ($rule['id'] ?? '') : '');
                continue;
            }
            $compiled[] = $result;
        }

        $index = [];
        foreach (self::AREAS as $area) {
            foreach (self::METHODS as $method) {
                $ids = [];
                $input = false;
                foreach ($compiled as $i => $rule) {
                    if (self::applies($rule, $area, $method)) {
                        $ids[] = $i;
                        $input = $input || $rule['input'];
                    }
                }
                $index[$area][$method] = ['ids' => $ids, 'input' => $input];
            }
        }

        return ['rules' => $compiled, 'index' => $index, 'dropped' => $dropped];
    }

    /**
     * @return array{rules: list<array>, input: bool}
     */
    public function select(array $compiled, string $area, string $method): array
    {
        $method = strtoupper($method);
        $entry = $compiled['index'][$area][$method] ?? null;
        $rules = [];
        $input = false;
        if ($entry !== null) {
            foreach ($entry['ids'] as $id) {
                $rules[] = $compiled['rules'][$id];
            }
            return ['rules' => $rules, 'input' => $entry['input']];
        }
        foreach ($compiled['rules'] as $rule) {
            if (self::applies($rule, $area, $method)) {
                $rules[] = $rule;
                $input = $input || $rule['input'];
            }
        }
        return ['rules' => $rules, 'input' => $input];
    }

    private static function applies(array $rule, string $area, string $method): bool
    {
        return ($rule['areas'] === [] || isset($rule['areas'][$area]))
            && ($rule['methods'] === [] || isset($rule['methods'][$method]));
    }

    private function compileRule(array $rule): ?array
    {
        $id = $rule['id'] ?? '';
        $conditions = $rule['conditions'] ?? [];
        if (!is_string($id) || $id === '' || !is_array($conditions) || $conditions === []) {
            return null;
        }

        $compiled = [];
        foreach ($conditions as $condition) {
            $result = is_array($condition) ? $this->compileCondition($condition) : null;
            if ($result === null) {
                return null;
            }
            $compiled[] = $result;
        }
        $order = array_flip(array_keys(self::OPS));
        usort($compiled, static fn (array $a, array $b): int => $order[$a['target']] <=> $order[$b['target']]);

        $input = false;
        foreach ($compiled as $condition) {
            $input = $input || str_starts_with($condition['target'], 'input.');
        }

        return [
            'id' => $id,
            'mode' => (string)($rule['mode'] ?? 'block'),
            'source' => (string)($rule['source'] ?? ''),
            'areas' => array_fill_keys(array_map('strval', (array)($rule['areas'] ?? [])), true),
            'methods' => array_fill_keys(array_map('strtoupper', array_map('strval', (array)($rule['methods'] ?? []))), true),
            'input' => $input,
            'conditions' => $compiled,
        ];
    }

    /**
     * Whether the pattern uses ^, $, \A, \z, \Z or \G outside a character class. Unanchored patterns can be
     * tried once against all values joined by NUL: a match inside one value is also a match in the joined text.
     */
    private static function anchored(string $pattern): bool
    {
        $end = strrpos($pattern, $pattern[0] ?? '');
        $body = $end ? substr($pattern, 1, $end - 1) : $pattern;
        $body = preg_replace('/\\\\[^AzZG]/', '', $body) ?? $body;
        $body = preg_replace('/\[[^\]]*\]/', '', $body) ?? $body;
        return (bool)preg_match('/[\^$]|\\\\[AzZG]/', $body);
    }

    /**
     * The pattern's text when it has no regex syntax (e.g. ~evil~i), so a substring check can gate it.
     */
    private static function plainLiteral(string $pattern): ?string
    {
        $delimiter = $pattern[0] ?? '';
        if ($delimiter === '' || ctype_alnum($delimiter) || str_contains('([{<\\', $delimiter)) {
            return null;
        }
        $end = strrpos($pattern, $delimiter);
        if ($end === false || $end === 0 || str_contains(substr($pattern, $end + 1), 'x')) {
            return null;
        }
        $body = str_replace('\\' . $delimiter, $delimiter, substr($pattern, 1, $end - 1));
        if ($body === '' || preg_match('/[\\\\^$.\[\]|()?*+{}]/', $body)) {
            return null;
        }
        return strtolower($body);
    }

    private function compileCondition(array $condition): ?array
    {
        $target = $condition['target'] ?? null;
        $op = $condition['op'] ?? null;
        if (!is_string($target) || !isset(self::OPS[$target]) || !in_array($op, self::OPS[$target], true)) {
            return null;
        }
        $values = array_map('strval', (array)($condition['value'] ?? []));
        // An empty value would match everything (e.g. an empty prefix): reject the rule.
        if ($values === [] || in_array('', $values, true)) {
            return null;
        }

        if ($target === 'ip') {
            $exact = [];
            $cidr = [];
            foreach ($values as $value) {
                if (str_contains($value, '/')) {
                    $parsed = Cidr::parse($value);
                    if ($parsed === null) {
                        return null;
                    }
                    $cidr[] = $parsed;
                    continue;
                }
                $packed = Cidr::pack($value);
                if ($packed === null) {
                    return null;
                }
                $exact[(string)inet_ntop($packed)] = true;
            }
            return ['target' => $target, 'op' => $op, 'exact' => $exact, 'cidr' => $cidr];
        }

        if ($target === 'input.keys') {
            $set = [];
            foreach ($values as $value) {
                $set[RequestData::normalizeKey($value)] = true;
            }
            return ['target' => $target, 'op' => $op, 'set' => $set];
        }

        if ($op === 'regex') {
            foreach ($values as $pattern) {
                if (@preg_match($pattern, '') === false) {
                    return null;
                }
            }
            // literal: one string or a list of alternatives; every match must contain one of them.
            $literals = array_values(array_filter(array_map(
                static fn ($l): string => strtolower((string)$l),
                (array)($condition['literal'] ?? [])
            ), static fn (string $l): bool => $l !== ''));
            if ($literals === [] && count($values) === 1 && ($plain = self::plainLiteral($values[0])) !== null) {
                $literals = [$plain];
            }
            return [
                'target' => $target,
                'op' => $op,
                'patterns' => $values,
                'literals' => $literals,
                'scan' => array_map(static fn (string $p): bool => !self::anchored($p), $values),
            ];
        }

        if ($target === 'path') {
            $values = array_map([RequestDataBuilder::class, 'normalizePath'], $values);
            // '/' or 'index.php' normalise to '' and would match every path: reject the rule.
            if (in_array('', $values, true)) {
                return null;
            }
            return ['target' => $target, 'op' => $op, 'values' => $values];
        }

        return ['target' => $target, 'op' => $op, 'values' => array_map('strtolower', $values)];
    }
}
