<?php

use PHPUnit\Framework\TestCase;
use TypechoPlugin\TwoFactor\Totp;

/**
 * TwoFactor 纯逻辑测试：Base32、RFC 6238 向量、容差/重放、恢复码。
 */
class TwoFactorTotpTest extends TestCase
{
    private const RFC_SECRET_BYTES = '12345678901234567890';
    private const RFC_SECRET_BASE32 = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testBase32RoundTrip()
    {
        $encoded = Totp::base32Encode(self::RFC_SECRET_BYTES);
        $this->assertSame(self::RFC_SECRET_BASE32, $encoded);
        $this->assertSame(self::RFC_SECRET_BYTES, Totp::base32Decode($encoded));
        $this->assertSame(self::RFC_SECRET_BYTES, Totp::base32Decode(strtolower($encoded) . '===='));

        $secret = Totp::generateSecret();
        $this->assertSame(32, strlen($secret));
        $this->assertSame(20, strlen((string) Totp::base32Decode($secret)));
    }

    public function testBase32RejectsInvalidInput()
    {
        $this->assertNull(Totp::base32Decode(''));
        $this->assertNull(Totp::base32Decode('ABC0189!'));
    }

    public function testRfc6238Sha1Vectors()
    {
        $vectors = [
            59 => '94287082',
            1111111109 => '07081804',
            1111111111 => '14050471',
            1234567890 => '89005924',
            2000000000 => '69279037',
            20000000000 => '65353130',
        ];

        foreach ($vectors as $time => $expected) {
            $this->assertSame($expected, Totp::totp(self::RFC_SECRET_BYTES, $time, 30, 8));
        }

        $this->assertSame('287082', Totp::totp(self::RFC_SECRET_BYTES, 59));
    }

    public function testVerifyWindowAndReplayProtection()
    {
        $secret = self::RFC_SECRET_BASE32;
        $now = 1234567890;
        $currentStep = intdiv($now, 30);
        $currentCode = Totp::totp(self::RFC_SECRET_BYTES, $now);

        $matched = null;
        $this->assertTrue(Totp::verify($secret, $currentCode, $now, 0, 30, 0, $matched));
        $this->assertSame($currentStep, $matched);

        // 容差外拒绝
        $this->assertFalse(Totp::verify($secret, $currentCode, $now + 60, 1));
        // 容差内接受前后各一个窗口
        $this->assertTrue(Totp::verify($secret, $currentCode, $now + 30, 1));
        $this->assertTrue(Totp::verify($secret, $currentCode, $now - 30, 1));

        // 最近一次已用时间步不能再通过
        $this->assertFalse(Totp::verify($secret, $currentCode, $now, 1, 30, $currentStep));
        // 非法格式/错误密钥
        $this->assertFalse(Totp::verify($secret, 'abcdef', $now));
        $this->assertFalse(Totp::verify($secret, '12345', $now));
        $this->assertFalse(Totp::verify('!!!!', $currentCode, $now));
    }

    public function testRecoveryCodesAndHashing()
    {
        $codes = Totp::generateRecoveryCodes(8, 10);
        $this->assertCount(8, $codes);
        $this->assertCount(8, array_unique($codes));

        $hashes = array_map([Totp::class, 'hashRecoveryCode'], $codes);
        $matched = null;

        $this->assertTrue(Totp::verifyRecoveryCode($hashes, $codes[0], $matched));
        $this->assertSame(Totp::hashRecoveryCode($codes[0]), $matched);
        // 忽略大小写与分隔符
        $formatted = substr($codes[1], 0, 5) . '-' . substr($codes[1], 5);
        $this->assertTrue(Totp::verifyRecoveryCode($hashes, strtolower($formatted)));
        $this->assertFalse(Totp::verifyRecoveryCode($hashes, 'NOT-A-CODE'));
        $this->assertFalse(Totp::verifyRecoveryCode($hashes, ''));
    }

    public function testBuildUri()
    {
        $uri = Totp::buildUri('ABC234', 'admin');
        $this->assertStringStartsWith('otpauth://totp/Typecho:admin?', $uri);
        $this->assertStringContainsString('secret=ABC234', $uri);
        $this->assertStringContainsString('issuer=Typecho', $uri);
        $this->assertStringContainsString('digits=6', $uri);
        $this->assertStringContainsString('period=30', $uri);
    }
}
