<?php

use Typecho\Db;
use TypechoPlugin\TwoFactor\Plugin;
use TypechoPlugin\TwoFactor\Totp;

/**
 * TwoFactor 安全边界测试：challenge 生命周期、尝试上限、TOTP 重放、恢复码单次消费、CSRF 作用域。
 */
class TwoFactorSecurityTest extends SqliteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Plugin::createTable();
        $this->insertUser(1, 'admin');
        $this->insertUser(2, 'editor');
    }

    private function insertUser(int $uid, string $name): void
    {
        $this->db->query($this->db->insert('table.users')->rows([
            'uid' => $uid,
            'name' => $name,
            'password' => 'hash',
            'mail' => $name . '@example.com',
            'screenName' => $name,
            'created' => time(),
            'activated' => time(),
            'logged' => 0,
            'group' => 'administrator',
            'authCode' => '',
        ]), Db::WRITE);
    }

    private function enableUser(int $uid, int $now): array
    {
        $secret = Plugin::beginEnrollment($uid);
        $bytes = (string) Totp::base32Decode($secret);
        $code = Totp::totp($bytes, $now);
        $codes = Plugin::confirmEnrollment($uid, $code, $now);
        $this->assertNotNull($codes);
        return [$secret, $bytes, $codes];
    }

    public function testChallengeLifecycle()
    {
        $now = 1700000000;
        $this->enableUser(1, $now);

        $token = Plugin::startChallenge(1, 2592000, 'http://example.com/admin/post.php', 300, $now);
        $this->assertSame(32, strlen($token));

        $uid = 0;
        $row = Plugin::findChallenge($token, $now + 10, $uid);
        $this->assertNotNull($row);
        $this->assertSame(1, $uid);
        $this->assertSame(hash('sha256', $token), $row['challengeHash']);
        $this->assertSame($now + 300, (int) $row['challengeExpires']);
        $this->assertSame(2592000, (int) $row['challengeExpire']);
        $this->assertSame('http://example.com/admin/post.php', $row['challengeReferer']);

        // 过期、篡改、空 token 均拒绝
        $this->assertNull(Plugin::findChallenge($token, $now + 300));
        $this->assertNull(Plugin::findChallenge($token . 'x', $now + 10));
        $this->assertNull(Plugin::findChallenge('', $now + 10));

        Plugin::clearChallenge(1, $now + 20);
        $this->assertNull(Plugin::findChallenge($token, $now + 20));
        $row = Plugin::rowFor(1);
        $this->assertNull($row['challengeHash']);
        $this->assertSame(0, (int) $row['challengeExpires']);
        $this->assertSame(0, (int) $row['challengeAttempts']);
        $this->assertSame(0, (int) $row['challengeExpire']);
        $this->assertNull($row['challengeReferer']);
    }

    public function testChallengeAttemptsLimit()
    {
        $now = 1700000000;
        $this->enableUser(1, $now);
        $token = Plugin::startChallenge(1, 0, '', 300, $now);

        $result = Plugin::bumpChallengeAttempts(1, 5, $now);
        $this->assertSame(1, $result['attempts']);
        $this->assertFalse($result['exhausted']);

        for ($i = 2; $i <= 4; $i++) {
            $result = Plugin::bumpChallengeAttempts(1, 5, $now);
            $this->assertSame($i, $result['attempts']);
            $this->assertFalse($result['exhausted']);
        }

        $result = Plugin::bumpChallengeAttempts(1, 5, $now);
        $this->assertSame(5, $result['attempts']);
        $this->assertTrue($result['exhausted']);
        $this->assertNull(Plugin::findChallenge($token, $now));

        $row = Plugin::rowFor(1);
        $this->assertNull($row['challengeHash']);
        $this->assertSame(0, (int) $row['challengeAttempts']);
    }

    public function testTotpReplayAndRecoverySingleUse()
    {
        $now = 1700000000;
        [$secret, $bytes, $codes] = $this->enableUser(1, $now);
        $this->assertTrue(Plugin::isEnabled(1));

        $nextCode = Totp::totp($bytes, $now + 30);
        $this->assertTrue(Plugin::verifySecondFactor(1, $nextCode, $now + 30));
        // 同一个验证码/时间步不可重放
        $this->assertFalse(Plugin::verifySecondFactor(1, $nextCode, $now + 30));

        // 恢复码忽略大小写可用一次
        $recovery = strtolower($codes[0]);
        $this->assertTrue(Plugin::verifySecondFactor(1, $recovery, $now + 60));
        $this->assertFalse(Plugin::verifySecondFactor(1, $codes[0], $now + 60));

        $row = Plugin::rowFor(1);
        $remaining = json_decode((string) $row['recovery'], true);
        $this->assertCount(7, $remaining);
    }

    public function testEnrollmentConfirmRejectsWrongCode()
    {
        $now = 1700000000;
        $secret = Plugin::beginEnrollment(2);
        $this->assertFalse(Plugin::isEnabled(2));

        $bytes = (string) Totp::base32Decode($secret);
        $wrong = Totp::totp($bytes, $now + 600);
        $this->assertNull(Plugin::confirmEnrollment(2, $wrong, $now));
        $this->assertFalse(Plugin::isEnabled(2));

        $codes = Plugin::confirmEnrollment(2, Totp::totp($bytes, $now), $now);
        $this->assertNotNull($codes);
        $this->assertTrue(Plugin::isEnabled(2));

        // 已启用后不能再次走确认流程覆盖密钥
        $this->assertNull(Plugin::confirmEnrollment(2, Totp::totp($bytes, $now + 30), $now + 30));
    }

    public function testDisableRemovesSecondFactor()
    {
        $now = 1700000000;
        $this->enableUser(1, $now);
        Plugin::disable(1);

        $this->assertFalse(Plugin::isEnabled(1));
        $this->assertNull(Plugin::rowFor(1));
        $this->assertFalse(Plugin::verifySecondFactor(1, '000000', $now));
    }

    public function testCsrfTokensScoped()
    {
        $this->assertSame(Plugin::panelCsrf(1, 'secret'), Plugin::panelCsrf(1, 'secret'));
        $this->assertNotSame(Plugin::panelCsrf(1, 'secret'), Plugin::panelCsrf(2, 'secret'));
        $this->assertNotSame(Plugin::panelCsrf(1, 'secret'), Plugin::panelCsrf(1, 'other'));
        $this->assertSame(64, strlen(Plugin::panelCsrf(1, 'secret')));

        $a = Plugin::loginCsrf(1, 'hash-a', 'secret');
        $this->assertSame($a, Plugin::loginCsrf(1, 'hash-a', 'secret'));
        $this->assertNotSame($a, Plugin::loginCsrf(1, 'hash-b', 'secret'));
        $this->assertNotSame($a, Plugin::loginCsrf(2, 'hash-a', 'secret'));
        $this->assertNotSame($a, Plugin::loginCsrf(1, 'hash-a', 'other'));
    }

    public function testLoginHookSkipsDisabledUsersAndTemporaryLogin()
    {
        // 未启用 2FA 的用户走原登录流程
        $this->assertNull(Plugin::loginVerify(null, ['uid' => 1], 'admin', 'pass', false, 0));

        $now = 1700000000;
        $this->enableUser(1, $now);

        // XML-RPC 临时登录豁免
        $this->assertNull(Plugin::loginVerify(null, ['uid' => 1], 'admin', 'pass', true, 0));
        // 不存在的用户 uid 也不拦截
        $this->assertNull(Plugin::loginVerify(null, ['uid' => 99], 'ghost', 'pass', false, 0));
    }
}
