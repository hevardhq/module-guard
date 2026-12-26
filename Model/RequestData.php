<?php
declare(strict_types=1);

namespace Hevard\Guard\Model;

/**
 * What the rules look at for one request. Input is loaded lazily, at most once.
 */
final class RequestData
{
    /** @var array{keys: array<string, true>, values: string[]}|null */
    private ?array $input = null;
    private ?string $haystack = null;
    private ?string $joined = null;
    private string|false|null $packedIp = false;

    public function __construct(
        private readonly string $area,
        private readonly string $method,
        private readonly string $path,
        private readonly string $ip,
        private readonly \Closure $inputLoader
    ) {
    }

    public function area(): string
    {
        return $this->area;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function ip(): string
    {
        return $this->ip;
    }

    /**
     * @return array<string, true> normalised keys as a set
     */
    public function inputKeys(): array
    {
        return $this->input()['keys'];
    }

    /**
     * @return string[]
     */
    public function inputValues(): array
    {
        return $this->input()['values'];
    }

    /**
     * Binary form of the client IP (null when invalid), computed once per request.
     */
    public function packedIp(): ?string
    {
        if ($this->packedIp === false) {
            $this->packedIp = Cidr::pack($this->ip);
        }
        return $this->packedIp;
    }

    public function canonicalIp(): ?string
    {
        $packed = $this->packedIp();
        return $packed === null ? null : (string)inet_ntop($packed);
    }

    /**
     * All input values lowercased and joined by NUL, built once: one substring search covers every value.
     */
    public function inputHaystack(): string
    {
        return $this->haystack ??= strtolower(implode("\0", $this->inputValues()));
    }

    /**
     * All input values in their original case joined by NUL, for one regex pass over the whole input.
     */
    public function inputJoined(): string
    {
        return $this->joined ??= implode("\0", $this->inputValues());
    }

    /**
     * Magento maps snake_case input keys onto camelCase setters, so compare without case or underscores.
     */
    public static function normalizeKey(string $key): string
    {
        return str_replace('_', '', strtolower($key));
    }

    private function input(): array
    {
        return $this->input ??= ($this->inputLoader)();
    }
}
