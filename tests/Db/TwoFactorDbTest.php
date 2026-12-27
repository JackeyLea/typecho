<?php

use TypechoPlugin\TwoFactor\Plugin;
use TypechoPlugin\TwoFactor\Totp;

/**
 * TwoFactor 插件表结构与持久化测试（SQLite）。
 */
class TwoFactorDbTest extends SqliteTestCase
{
    public function testCreateTableIsIdempotentAndPersistsFields()
    {
        Plugin::createTable();
        Plugin::createTable();

        $secret = Plugin::beginEnrollment(7);
        $row = Plugin::rowFor(7);
        $this->assertNotNull($row);
        $this->assertSame($secret, $row['secret']);
        $this->assertSame(0, (int) $row['enabled']);
        $this->assertNull($row['recovery']);
        $this->assertSame(0, (int) $row['lastStep']);

        $now = 1700000000;
        $codes = Plugin::confirmEnrollment(7, Totp::totp((string) Totp::base32Decode($secret), $now), $now);
        $this->assertCount(Plugin::RECOVERY_COUNT, $codes);

        $row = Plugin::rowFor(7);
        $this->assertSame(1, (int) $row['enabled']);
        $this->assertSame($now, (int) $row['updated']);
        $hashes = json_decode((string) $row['recovery'], true);
        $this->assertCount(Plugin::RECOVERY_COUNT, $hashes);
        $this->assertSame(Totp::hashRecoveryCode($codes[0]), $hashes[0]);
        $this->assertGreaterThan(0, (int) $row['lastStep']);
    }

    public function testChallengeFieldsPersistedAndCleared()
    {
        Plugin::createTable();
        $secret = Plugin::beginEnrollment(8);
        $now = 1700000000;
        Plugin::confirmEnrollment(8, Totp::totp((string) Totp::base32Decode($secret), $now), $now);

        $token = Plugin::startChallenge(8, 3600, 'http://example.com/admin/', 240, $now);
        $row = Plugin::rowFor(8);
        $this->assertSame(hash('sha256', $token), $row['challengeHash']);
        $this->assertSame($now + 240, (int) $row['challengeExpires']);
        $this->assertSame(0, (int) $row['challengeAttempts']);
        $this->assertSame(3600, (int) $row['challengeExpire']);
        $this->assertSame('http://example.com/admin/', $row['challengeReferer']);

        Plugin::bumpChallengeAttempts(8, 5, $now + 1);
        $row = Plugin::rowFor(8);
        $this->assertSame(1, (int) $row['challengeAttempts']);

        Plugin::clearChallenge(8, $now + 2);
        $row = Plugin::rowFor(8);
        $this->assertNull($row['challengeHash']);
        $this->assertSame($now + 2, (int) $row['updated']);
    }

    public function testRegenerateRecoveryReplacesOldHashes()
    {
        Plugin::createTable();
        $secret = Plugin::beginEnrollment(9);
        $now = 1700000000;
        $oldCodes = Plugin::confirmEnrollment(9, Totp::totp((string) Totp::base32Decode($secret), $now), $now);

        $newCodes = Plugin::regenerateRecovery(9);
        $this->assertNotNull($newCodes);
        $this->assertCount(Plugin::RECOVERY_COUNT, $newCodes);
        $this->assertNotSame($oldCodes, $newCodes);

        $this->assertFalse(Plugin::verifySecondFactor(9, $oldCodes[0], $now + 60));
        $this->assertTrue(Plugin::verifySecondFactor(9, $newCodes[0], $now + 60));

        $row = Plugin::rowFor(9);
        $hashes = json_decode((string) $row['recovery'], true);
        $this->assertCount(Plugin::RECOVERY_COUNT - 1, $hashes);
        $this->assertNotContains(Totp::hashRecoveryCode($newCodes[0]), $hashes);
    }

    public function testDisableDeletesRow()
    {
        Plugin::createTable();
        $secret = Plugin::beginEnrollment(10);
        $now = 1700000000;
        Plugin::confirmEnrollment(10, Totp::totp((string) Totp::base32Decode($secret), $now), $now);
        $this->assertTrue(Plugin::isEnabled(10));

        Plugin::disable(10);
        $this->assertNull(Plugin::rowFor(10));
        $this->assertFalse(Plugin::isEnabled(10));
        $this->assertNull(Plugin::regenerateRecovery(10));
    }
}
