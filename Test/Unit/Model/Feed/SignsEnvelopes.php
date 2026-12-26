<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model\Feed;

/**
 * Fixed Ed25519 test key (seed = 32 × 0x01) and envelope builder. Also the API doc's §9 test vector.
 */
trait SignsEnvelopes
{
    private static function keyPair(): string
    {
        return sodium_crypto_sign_seed_keypair(str_repeat("\x01", 32));
    }

    private static function publicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey(self::keyPair()));
    }

    /**
     * The offline rule-file key (seed = 32 × 0x03), separate from the server key above.
     */
    private static function rulesKeyPair(): string
    {
        return sodium_crypto_sign_seed_keypair(str_repeat("\x03", 32));
    }

    private static function rulesPublicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey(self::rulesKeyPair()));
    }

    private static function signRules(string $bytes, ?string $secret = null): string
    {
        return base64_encode(sodium_crypto_sign_detached($bytes, $secret ?? sodium_crypto_sign_secretkey(self::rulesKeyPair())));
    }

    private static function envelope(string $payload, string $keyId = 'test-1', ?string $secret = null): string
    {
        $secret ??= sodium_crypto_sign_secretkey(self::keyPair());
        return json_encode([
            'key_id' => $keyId,
            'payload' => base64_encode($payload),
            'signature' => base64_encode(sodium_crypto_sign_detached($payload, $secret)),
        ]);
    }
}
