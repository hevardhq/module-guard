<?php
declare(strict_types=1);

namespace Hevard\Guard\Model\Feed;

use Magento\Framework\App\ProductMetadataInterface;

/**
 * Minimal curl transport for the feed: size cap enforced while receiving, no redirects, short timeouts.
 */
class Http
{
    private const CONNECT_TIMEOUT = 5;
    private const TIMEOUT = 15;
    private const LOOPBACK = ['127.0.0.1', 'localhost', '[::1]'];

    public function __construct(private readonly ProductMetadataInterface $productMetadata)
    {
    }

    /**
     * https anywhere; plain http only on loopback (local development).
     */
    public static function allowedUrl(string $url): bool
    {
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }
        return $scheme === 'https' || ($scheme === 'http' && in_array($host, self::LOOPBACK, true));
    }

    /**
     * @return array{status: int, body: string}
     */
    public function request(string $method, string $url, ?string $jsonBody, int $maxBytes): array
    {
        if (!self::allowedUrl($url)) {
            throw new FeedException(sprintf('Refused to contact %s: only https (or http on localhost) is allowed.', $url));
        }
        $body = '';
        $tooBig = false;
        $headers = [
            'Accept: application/json',
            sprintf('User-Agent: HevardGuard/%s (Magento %s)', Updater::MODULE_VERSION, $this->productMetadata->getVersion()),
        ];
        if ($jsonBody !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$tooBig, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooBig = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($jsonBody !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
        }
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($tooBig) {
            throw new FeedException(sprintf('Response from %s is larger than %d bytes.', $url, $maxBytes));
        }
        if ($ok === false) {
            throw new FeedException(sprintf('Could not reach %s: %s', $url, $error));
        }
        return ['status' => $status, 'body' => $body];
    }
}
