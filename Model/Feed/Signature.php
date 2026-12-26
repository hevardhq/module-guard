<?php
declare(strict_types=1);

namespace Hevard\Guard\Model\Feed;

use Magento\Framework\App\DeploymentConfig;

/**
 * Verifies a signed feed envelope {key_id, payload, signature} (API §2.2) and returns the exact payload bytes.
 * Rule files have their own keys (API §3), kept off the server, so a taken-over server can't send its own rules.
 */
class Signature
{
    public const ENV_PATH = 'hevard_guard/trusted_keys';
    public const ENV_PATH_RULES = 'hevard_guard/trusted_rule_keys';

    /**
     * @param array<string, string> $trustedKeys key id => base64 Ed25519 public key, shipped in di.xml
     * @param array<string, string> $trustedRuleKeys same, for rule files
     */
    public function __construct(
        private readonly DeploymentConfig $deploymentConfig,
        private readonly array $trustedKeys = [],
        private readonly array $trustedRuleKeys = []
    ) {
    }

    public function verify(string $body): string
    {
        $envelope = json_decode($body, true);
        if (!is_array($envelope) || array_is_list($envelope)
            || !is_string($envelope['key_id'] ?? null)
            || !is_string($envelope['payload'] ?? null)
            || !is_string($envelope['signature'] ?? null)
        ) {
            throw new FeedException('Invalid response from the update server (not a signed envelope).');
        }
        $publicKey = $this->publicKey($this->trustedKeys, self::ENV_PATH, $envelope['key_id']);
        if ($publicKey === null) {
            throw new FeedException(sprintf('Update server signed with an unknown key (%s).', $envelope['key_id']));
        }
        $payload = base64_decode($envelope['payload'], true);
        if ($payload === false || !self::isValid($envelope['signature'], $payload, $publicKey)) {
            throw new FeedException('Update server response has an invalid signature.');
        }
        return $payload;
    }

    /**
     * Checks the detached signature of the exact rule file bytes.
     */
    public function verifyRules(string $bytes, string $keyId, string $signature): void
    {
        $publicKey = $this->publicKey($this->trustedRuleKeys, self::ENV_PATH_RULES, $keyId);
        if ($publicKey === null) {
            throw new FeedException(sprintf('Rule bundle is signed with an unknown key (%s).', $keyId));
        }
        if (!self::isValid($signature, $bytes, $publicKey)) {
            throw new FeedException('Rule bundle has an invalid signature.');
        }
    }

    /**
     * Shipped keys win over env.php keys with the same id.
     */
    private function publicKey(array $shipped, string $envPath, string $keyId): ?string
    {
        $env = $this->deploymentConfig->get($envPath);
        $keys = $shipped + (is_array($env) ? $env : []);
        $publicKey = base64_decode((string)($keys[$keyId] ?? ''), true);
        return $publicKey !== false && strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $publicKey : null;
    }

    private static function isValid(string $base64Signature, string $bytes, string $publicKey): bool
    {
        $signature = base64_decode($base64Signature, true);
        return $signature !== false && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($signature, $bytes, $publicKey);
    }
}
