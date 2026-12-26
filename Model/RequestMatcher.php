<?php
declare(strict_types=1);

namespace Hevard\Guard\Model;

use Psr\Log\LoggerInterface;

/**
 * Evaluates one compiled rule against a request. Area and method are filtered earlier by RuleCompiler::select().
 */
class RequestMatcher
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function matches(array $rule, RequestData $request): bool
    {
        foreach ($rule['conditions'] as $condition) {
            if (!$this->condition($condition, $rule['id'], $request)) {
                return false;
            }
        }
        return $rule['conditions'] !== [];
    }

    private function condition(array $condition, string $ruleId, RequestData $request): bool
    {
        return match ($condition['target']) {
            'path' => $this->strings([$request->path()], $condition, $ruleId),
            'ip' => $this->ip($request, $condition),
            'input.keys' => $this->keys($request->inputKeys(), $condition['set']),
            'input.values' => $this->literalPresent($request, $condition)
                && $this->strings($request->inputValues(), $this->scanJoined($request, $condition), $ruleId),
            default => false,
        };
    }

    private function keys(array $requestKeys, array $ruleKeys): bool
    {
        foreach ($ruleKeys as $key => $unused) {
            if (isset($requestKeys[$key])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Cheap gate before per-value checks: the condition's literal(s) must appear somewhere in the input.
     */
    private function literalPresent(RequestData $request, array $condition): bool
    {
        $literals = $condition['op'] === 'regex'
            ? $condition['literals']
            : $condition['values'];
        if ($literals === []) {
            return true;
        }
        $haystack = $request->inputHaystack();
        foreach ($literals as $literal) {
            if (str_contains($haystack, $literal)) {
                return true;
            }
        }
        return false;
    }

    private static function containsAny(string $subject, array $literals): bool
    {
        foreach ($literals as $literal) {
            if (stripos($subject, $literal) !== false) {
                return true;
            }
        }
        return false;
    }

    private function ip(RequestData $request, array $condition): bool
    {
        $packed = $request->packedIp();
        if ($packed === null) {
            return false;
        }
        if ($condition['exact'] !== [] && isset($condition['exact'][$request->canonicalIp()])) {
            return true;
        }
        foreach ($condition['cidr'] as $parsed) {
            if (Cidr::matchesParsed($packed, $parsed)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string[] $subjects
     */
    /**
     * Drops unanchored patterns that do not match anywhere in the joined input: one regex pass instead of one per value.
     * Patterns that match the joined text are still confirmed value by value, so a match never spans two values.
     */
    private function scanJoined(RequestData $request, array $condition): array
    {
        if ($condition['op'] !== 'regex' || !isset($condition['scan'])) {
            return $condition;
        }
        $patterns = [];
        foreach ($condition['patterns'] as $i => $pattern) {
            if (!$condition['scan'][$i] || preg_match($pattern, $request->inputJoined()) !== 0) {
                $patterns[] = $pattern; // anchored, matched, or regex error: check value by value
            }
        }
        $condition['patterns'] = $patterns;
        return $condition;
    }

    private function strings(array $subjects, array $condition, string $ruleId): bool
    {
        if ($condition['op'] === 'regex') {
            if ($condition['patterns'] === []) {
                return false;
            }
            $literals = $condition['literals'];
            foreach ($subjects as $subject) {
                if ($literals !== [] && !self::containsAny($subject, $literals)) {
                    continue;
                }
                foreach ($condition['patterns'] as $pattern) {
                    $result = preg_match($pattern, $subject);
                    if ($result === 1) {
                        return true;
                    }
                    if ($result === false) {
                        // Fail open: a pattern that errors (e.g. backtrack limit) never blocks.
                        $this->logger->warning('Hevard_Guard regex error', [
                            'rule' => $ruleId,
                            'error' => preg_last_error_msg(),
                        ]);
                        return false;
                    }
                }
            }
            return false;
        }

        foreach ($subjects as $subject) {
            foreach ($condition['values'] as $value) {
                $hit = match ($condition['op']) {
                    'equals' => strcasecmp($subject, $value) === 0,
                    'prefix' => strncasecmp($subject, $value, strlen($value)) === 0,
                    'contains' => stripos($subject, $value) !== false,
                    default => false,
                };
                if ($hit) {
                    return true;
                }
            }
        }
        return false;
    }
}
