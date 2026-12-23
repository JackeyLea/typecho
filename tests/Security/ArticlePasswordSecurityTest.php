<?php

use Typecho\Db;
use TypechoPlugin\ArticlePassword\Plugin;

/**
 * ArticlePassword 安全边界测试：会话隔离、锁定与注销。
 */
class ArticlePasswordSecurityTest extends SqliteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Plugin::createTables();
        Plugin::resetCache();
    }

    private function insertContent(string $title = 'Secure'): int
    {
        return (int) $this->db->query($this->db->insert('table.contents')->rows([
            'title' => $title,
            'slug' => 'ap-sec-' . uniqid('', true),
            'text' => 'Secret body',
            'type' => 'post',
            'status' => 'publish',
            'created' => time(),
            'authorId' => 1,
        ]), Db::WRITE);
    }

    public function testSessionIsBoundToArticle()
    {
        $now = time();
        $token = Plugin::sessionToken(10, 20, $now + 3600, 'secret');

        $this->assertTrue(Plugin::sessionValid($token, 10, 'secret', $now));
        $this->assertFalse(Plugin::sessionValid($token, 11, 'secret', $now));
    }

    public function testTamperedTokenIsRejected()
    {
        $token = Plugin::sessionToken(10, 20, time() + 3600, 'secret');
        [$body] = explode('.', $token, 2);

        $this->assertFalse(Plugin::sessionValid($body . '.' . str_repeat('0', 64), 10, 'secret', time()));
    }

    public function testLockoutBlocksFurtherAttemptsForOneArticle()
    {
        $cid = $this->insertContent();
        $ipHash = Plugin::ipHash('10.0.0.1', 'secret');
        $settings = ['maxFailures' => 5, 'lockoutHours' => 24, 'sessionHours' => 24, 'excerptLength' => 160];

        for ($i = 0; $i < 5; $i++) {
            Plugin::recordFailure($cid, $ipHash, $settings);
        }

        $this->assertTrue(Plugin::isLockedOut($cid, $ipHash));
        $this->assertFalse(Plugin::isLockedOut($cid, Plugin::ipHash('10.0.0.2', 'secret')));
    }

    public function testRevokedPasswordCannotBeConsumed()
    {
        $cid = $this->insertContent();
        $id = Plugin::createPassword('revoked', 'secret', 0, 0, [$cid]);

        Plugin::revokePassword($id);
        Plugin::resetCache();

        $this->assertFalse(Plugin::isUsable(Plugin::passwordById($id), time()));
        $this->assertNull(Plugin::consumePassword($id, time()));
    }
}
