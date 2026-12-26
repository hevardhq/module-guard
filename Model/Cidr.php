<?php
declare(strict_types=1);

namespace Hevard\Guard\Model;

/**
 * IPv4/IPv6 address and CIDR range checks.
 */
final class Cidr
{
    public static function isValid(string $ipOrCidr): bool
    {
        return str_contains($ipOrCidr, '/')
            ? self::parse($ipOrCidr) !== null
            : self::pack($ipOrCidr) !== null;
    }

    /**
     * @return array{0: string, 1: int}|null [packed network, prefix bits]
     */
    public static function parse(string $cidr): ?array
    {
        [$address, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $packed = self::pack((string)$address);
        if ($packed === null || $bits === null || !ctype_digit($bits)) {
            return null;
        }
        $bits = (int)$bits;
        return $bits <= strlen($packed) * 8 ? [$packed, $bits] : null;
    }

    /**
     * @param array{0: string, 1: int} $parsed
     */
    public static function matchesParsed(string $packedIp, array $parsed): bool
    {
        [$network, $bits] = $parsed;
        if (strlen($packedIp) !== strlen($network)) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (strncmp($packedIp, $network, $bytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($packedIp[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    public static function matches(string $ip, string $ipOrCidr): bool
    {
        $packed = self::pack($ip);
        if ($packed === null) {
            return false;
        }
        if (!str_contains($ipOrCidr, '/')) {
            return $packed === self::pack($ipOrCidr);
        }
        $parsed = self::parse($ipOrCidr);
        return $parsed !== null && self::matchesParsed($packed, $parsed);
    }

    public static function pack(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($ip);
        return $packed === false ? null : $packed;
    }
}
