<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model\Feed;

use Hevard\Guard\Model\Feed\FeedException;
use Hevard\Guard\Model\Feed\Signature;
use Magento\Framework\App\DeploymentConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SignatureTest extends TestCase
{
    use SignsEnvelopes;

    private const PAYLOAD = '{"protocol":1,"nonce":"AAAAAAAAAAAAAAAAAAAAAA"}';
    // API doc §9 test vector: seed 32 × 0x01, key id test-1, payload above.
    private const VECTOR_SIGNATURE = 'E0qE7qj3XCwTNZOemDMlwdglIoIjItXbLzgtTtNaOpvm83sBBHQsnHGwIMCA6AQw3/THZXGN/qS4CM0kTv+cCQ==';
    private const VECTOR_PUBLIC_KEY = 'iojj3XQJ8ZX9UtstPLpdcspnCb8dlBIb83SIAbQPb1w=';
    // API doc §9 rule-file vector: seed 32 × 0x03, key id rules-1, the bytes below.
    private const RULES = '{"rules_version":"v1","rules":[]}';
    private const VECTOR_RULES_SIGNATURE = 'hwDrleyFXB1tKpzi/2Ud9b9DtdnRCClkwOZIRswAPdRfDj9GIU6D988yrC+1Ifln7j7tyS9pm0vP0kqsJTYyBg==';
    private const VECTOR_RULES_PUBLIC_KEY = '7UkoxijRwsbq6QM4kFmVYSlZJzpcY/k2NsFGFKyHN9E=';

    private function signature(array $diKeys = ['test-1' => null], ?array $envKeys = null, ?array $envRuleKeys = null): Signature
    {
        $deployment = $this->createMock(DeploymentConfig::class);
        $deployment->method('get')->willReturnMap([
            ['hevard_guard/trusted_keys', null, $envKeys],
            ['hevard_guard/trusted_rule_keys', null, $envRuleKeys],
        ]);
        $diKeys = array_map(static fn ($k) => $k ?? self::publicKey(), $diKeys);
        return new Signature($deployment, $diKeys, $envRuleKeys === null ? ['rules-1' => self::rulesPublicKey()] : []);
    }

    public function testVerifiesValidEnvelopeAndReturnsExactBytes(): void
    {
        $this->assertSame(self::PAYLOAD, $this->signature()->verify(self::envelope(self::PAYLOAD)));
    }

    public function testTestVectorSignatureIsStable(): void
    {
        $signature = json_decode(self::envelope(self::PAYLOAD), true)['signature'];
        $this->assertSame(self::VECTOR_PUBLIC_KEY, self::publicKey());
        $this->assertSame(self::VECTOR_SIGNATURE, $signature);
    }

    public function testRejectsUnknownKeyId(): void
    {
        $this->expectException(FeedException::class);
        $this->signature()->verify(self::envelope(self::PAYLOAD, 'other'));
    }

    public function testRejectsTamperedPayload(): void
    {
        $envelope = json_decode(self::envelope(self::PAYLOAD), true);
        $envelope['payload'] = base64_encode(str_replace('1', '2', self::PAYLOAD));
        $this->expectException(FeedException::class);
        $this->signature()->verify(json_encode($envelope));
    }

    public function testRejectsWrongSigner(): void
    {
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x02", 32)));
        $this->expectException(FeedException::class);
        $this->signature()->verify(self::envelope(self::PAYLOAD, 'test-1', $other));
    }

    public function testAcceptsEnvPhpKey(): void
    {
        $signature = $this->signature([], ['dev' => self::publicKey()]);
        $this->assertSame(self::PAYLOAD, $signature->verify(self::envelope(self::PAYLOAD, 'dev')));
    }

    public function testDiKeyWinsOverEnvPhpKeyWithSameId(): void
    {
        $other = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(str_repeat("\x02", 32))));
        $signature = $this->signature(['test-1' => null], ['test-1' => $other]);
        $this->assertSame(self::PAYLOAD, $signature->verify(self::envelope(self::PAYLOAD)));
    }

    /**
     * @dataProvider malformedEnvelopes
     */
    #[DataProvider('malformedEnvelopes')]
    public function testRejectsMalformedEnvelopes(string $body): void
    {
        $this->expectException(FeedException::class);
        $this->signature()->verify($body);
    }

    public static function malformedEnvelopes(): array
    {
        $good = ['key_id' => 'test-1', 'payload' => base64_encode('{}'), 'signature' => base64_encode(str_repeat('x', 64))];
        return [
            'not json' => ['nope'],
            'empty object' => ['{}'],
            'json list' => ['[1,2]'],
            'missing signature' => [json_encode(['key_id' => 'test-1', 'payload' => 'e30='])],
            'payload not base64' => [json_encode(['payload' => '***'] + $good)],
            'short signature' => [json_encode(['signature' => base64_encode('0123456789')] + $good)],
            'key_id int' => [json_encode(['key_id' => 5] + $good)],
            'bad key length' => [json_encode(['key_id' => 'bad'] + $good)],
        ];
    }

    public function testVerifiesRuleFile(): void
    {
        $this->expectNotToPerformAssertions();
        $this->signature()->verifyRules(self::RULES, 'rules-1', self::VECTOR_RULES_SIGNATURE);
    }

    public function testRuleFileVectorIsStable(): void
    {
        $this->assertSame(self::VECTOR_RULES_PUBLIC_KEY, self::rulesPublicKey());
        $this->assertSame(self::VECTOR_RULES_SIGNATURE, self::signRules(self::RULES));
    }

    public function testAcceptsEnvPhpRuleKey(): void
    {
        $this->expectNotToPerformAssertions();
        $this->signature([], null, ['dev' => self::rulesPublicKey()])->verifyRules(self::RULES, 'dev', self::signRules(self::RULES));
    }

    /**
     * @dataProvider badRuleSignatures
     */
    #[DataProvider('badRuleSignatures')]
    public function testRejectsBadRuleSignatures(string $bytes, string $keyId, string $signature): void
    {
        $this->expectException(FeedException::class);
        $this->signature()->verifyRules($bytes, $keyId, $signature);
    }

    public static function badRuleSignatures(): array
    {
        $server = sodium_crypto_sign_secretkey(self::keyPair());
        return [
            'changed file' => [self::RULES . ' ', 'rules-1', self::signRules(self::RULES)],
            'unknown key' => [self::RULES, 'other', self::signRules(self::RULES)],
            // The server key must never be able to vouch for a rule file.
            'server key under its own id' => [self::RULES, 'test-1', self::signRules(self::RULES, $server)],
            'server key under the rules id' => [self::RULES, 'rules-1', self::signRules(self::RULES, $server)],
            'not base64' => [self::RULES, 'rules-1', '***'],
            'short' => [self::RULES, 'rules-1', base64_encode('short')],
        ];
    }

    public function testRuleKeyCannotSignEnvelopes(): void
    {
        $this->expectException(FeedException::class);
        $this->signature()->verify(self::envelope(self::PAYLOAD, 'rules-1', sodium_crypto_sign_secretkey(self::rulesKeyPair())));
    }

    public function testRejectsBadTrustedKeyLength(): void
    {
        $this->expectException(FeedException::class);
        $this->signature(['test-1' => base64_encode('short')])->verify(self::envelope(self::PAYLOAD));
    }
}
