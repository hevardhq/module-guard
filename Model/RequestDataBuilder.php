<?php
declare(strict_types=1);

namespace Hevard\Guard\Model;

use Magento\Framework\HTTP\PhpEnvironment\Request;
use Magento\Framework\Webapi\Rest\Request as RestRequest;

/**
 * Builds RequestData from a Magento request: normalised path now, input (query + post + body) only when a rule asks.
 */
class RequestDataBuilder
{
    /** How many levels of JSON-inside-a-string values get decoded (e.g. GraphQL "variables"). */
    private const JSON_STRING_DEPTH = 3;

    public function build(Request $request, string $area, string $ip): RequestData
    {
        return new RequestData(
            $area,
            strtoupper((string)$request->getMethod()),
            self::normalizePath((string)$request->getPathInfo()),
            $ip,
            fn (): array => $this->loadInput($request, $area)
        );
    }

    public static function normalizePath(string $path): string
    {
        for ($pass = 0; $pass < 3; $pass++) {
            $decoded = rawurldecode($path);
            if ($decoded === $path) {
                break;
            }
            $path = $decoded;
        }
        $path = strtolower(str_replace('\\', '/', $path));
        $path = trim(preg_replace('~/+~', '/', $path) ?? $path, '/');
        if ($path === 'index.php') {
            return '';
        }
        if (str_starts_with($path, 'index.php/')) {
            $path = substr($path, 10);
        }
        // REST store code (rest/default/V1, rest/all/V1): Magento strips it after our plugin runs.
        $path = preg_replace('~^rest/(?!v1(?:/|$)|async(?:/|$))[^/]+/(?=(?:v1|async)(?:/|$))~', 'rest/', $path) ?? $path;
        // Magento's ActionList turns '_' into a class-path separator: address_file/upload == address/file_upload.
        if (str_contains($path, '_')) {
            $path = trim(preg_replace('~/+~', '/', str_replace('_', '/', $path)) ?? $path, '/');
        }
        return $path;
    }

    /**
     * GraphQL string literals decode \uXXXX and \u{X…} escapes, so rules must see the decoded text too.
     */
    public static function decodeGraphqlEscapes(string $query): string
    {
        return preg_replace_callback(
            '/\\\\u(?:\{([0-9a-fA-F]{1,6})\}|([0-9a-fA-F]{4}))/',
            static fn (array $m): string => (string)mb_chr((int)hexdec($m[1] !== '' ? $m[1] : $m[2]), 'UTF-8'),
            $query
        ) ?? $query;
    }

    /**
     * @return array{keys: array<string, true>, values: string[]}
     */
    public static function collect(array $data): array
    {
        $rawKeys = [];
        $values = [];
        self::walk($data, $rawKeys, $values, 0);
        // Normalise each distinct key once (bodies repeat the same keys many times).
        $keys = [];
        foreach ($rawKeys as $key => $unused) {
            $keys[RequestData::normalizeKey((string)$key)] = true;
        }
        return ['keys' => $keys, 'values' => $values];
    }

    private static function walk(array $data, array &$rawKeys, array &$values, int $stringDepth): void
    {
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $rawKeys[$key] = true;
            }
            if (is_string($value)) {
                $values[] = $value;
                if ($value !== '' && $stringDepth < self::JSON_STRING_DEPTH) {
                    $first = $value[0];
                    if (($first === '{' || $first === '[' || (ctype_space($first) && self::looksLikeJson($value)))
                        && is_array($decoded = json_decode($value, true))
                    ) {
                        self::walk($decoded, $rawKeys, $values, $stringDepth + 1);
                    }
                }
            } elseif (is_array($value)) {
                self::walk($value, $rawKeys, $values, $stringDepth);
            } elseif (is_int($value) || is_float($value)) {
                $values[] = (string)$value;
            }
        }
    }

    private static function looksLikeJson(string $value): bool
    {
        $trimmed = ltrim($value);
        return $trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[');
    }

    /**
     * @return array{keys: array<string, true>, values: string[]}
     */
    private function loadInput(Request $request, string $area): array
    {
        $sources = [$request->getQuery()->toArray(), $request->getPost()->toArray()];

        if ($request instanceof RestRequest) {
            try {
                // Memoised by Magento: its own later decode reuses this, and we see exactly what Magento sees.
                $sources[] = $request->getBodyParams();
                return self::collect($sources);
            } catch (\Throwable $e) {
                // fall through to our own body parsing
            }
        }

        $extraKeys = [];
        $extraValues = [];
        $content = (string)$request->getContent();
        if ($content !== '') {
            // getServer, not getHeader: Laminas header parsing throws on control bytes an attacker can send.
            $type = strtolower((string)$request->getServer('CONTENT_TYPE'));
            if (str_contains($type, 'json') || self::looksLikeJson($content)) {
                $decoded = json_decode($content, true);
                if (is_array($decoded)) {
                    $sources[] = $decoded;
                } else {
                    $extraValues[] = $content;
                }
            } elseif (str_contains($type, 'xml')) {
                $extraValues[] = $content;
                if (str_contains($content, '&')) {
                    // SOAP (libxml) decodes character references: &#123; is '{'.
                    $extraValues[] = html_entity_decode($content, ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
                preg_match_all('/<\s*(?:[\w.-]+:)?([\w.-]+)[\s>\/]/', $content, $matches);
                foreach ($matches[1] as $name) {
                    $extraKeys[RequestData::normalizeKey($name)] = true;
                }
            } elseif (!str_contains($type, 'form')) {
                $extraValues[] = $content;
            }
        }

        if ($area === 'graphql') {
            foreach ($sources as $source) {
                $query = $source['query'] ?? null;
                if (!is_string($query)) {
                    continue;
                }
                // Inline argument names (foo(input:{sourceData:…})) are keys just like JSON variables.
                preg_match_all('/([_A-Za-z][_0-9A-Za-z]*)\s*:/', $query, $matches);
                foreach ($matches[1] ?? [] as $name) {
                    $extraKeys[RequestData::normalizeKey($name)] = true;
                }
                if (str_contains($query, '\\u')) {
                    $extraValues[] = self::decodeGraphqlEscapes($query);
                }
            }
        }

        $input = self::collect($sources);
        $input['keys'] += $extraKeys;
        array_push($input['values'], ...$extraValues);
        return $input;
    }
}
