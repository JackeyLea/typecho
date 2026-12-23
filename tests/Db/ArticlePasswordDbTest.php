<?php

use Typecho\Db;
use TypechoPlugin\ArticlePassword\Plugin;

/**
 * ArticlePassword 数据库行为测试（SQLite）。
 */
class ArticlePasswordDbTest extends SqliteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Plugin::createTables();
        Plugin::resetCache();
    }

    protected function tearDown(): void
    {
        Plugin::resetCache();
        parent::tearDown();
    }

    private function insertContent(string $title = 'Protected'): int
    {
        return (int) $this->db->query($this->db->insert('table.contents')->rows([
            'title' => $title,
            'slug' => 'ap-' . uniqid('', true),
            'text' => 'Hello protected world',
            'type' => 'post',
            'status' => 'publish',
            'created' => time(),
            'authorId' => 1,
        ]), Db::WRITE);
    }

    public function testCreateConsumeAndRevoke()
    {
        $cid = $this->insertContent();
        $id = Plugin::createPassword('test', 'secret', 2, 0, [$cid]);

        $this->assertGreaterThan(0, $id);

        $passwords = Plugin::passwordsForCid($cid);
        $this->assertCount(1, $passwords);
        $this->assertTrue(Plugin::verifyPassword($passwords[0], 'secret'));
        $this->assertFalse(Plugin::verifyPassword($passwords[0], 'wrong'));

        $first = Plugin::consumePassword($id, time());
        $this->assertNotNull($first);
        $this->assertSame(1, (int) $first['views']);
        $this->assertSame('active', $first['status']);

        $second = Plugin::consumePassword($id, time());
        $this->assertNotNull($second);
        $this->assertSame(2, (int) $second['views']);
        $this->assertSame('revoked', $second['status']);

        $this->assertNull(Plugin::consumePassword($id, time()));
        $this->assertSame('revoked', Plugin::stateOf(Plugin::passwordById($id), time()));
    }

    public function testExpiredPasswordIsUnusableAndCleanupRevokes()
    {
        $cid = $this->insertContent();
        $id = Plugin::createPassword('expired', 'secret', 0, 0, [$cid]);

        $this->db->query($this->db->update('table.article_passwords')
            ->rows(['expiresAt' => time() - 1])->where('id = ?', $id), Db::WRITE);
        Plugin::resetCache();

        $password = Plugin::passwordById($id);
        $this->assertFalse(Plugin::isUsable($password, time()));
        $this->assertSame('expired', Plugin::stateOf($password, time()));
        $this->assertNull(Plugin::consumePassword($id, time()));

        $result = Plugin::cleanup();
        $this->assertGreaterThanOrEqual(1, $result['expired']);
        $this->assertSame('revoked', Plugin::stateOf(Plugin::passwordById($id), time()));
    }

    public function testAttemptsLockoutIsScopedToArticle()
    {
        $firstCid = $this->insertContent('First');
        $secondCid = $this->insertContent('Second');
        $ipHash = Plugin::ipHash('1.2.3.4', 'test-secret');
        $settings = ['maxFailures' => 5, 'lockoutHours' => 24, 'sessionHours' => 24, 'excerptLength' => 160];

        for ($i = 0; $i < 4; $i++) {
            Plugin::recordFailure($firstCid, $ipHash, $settings);
        }

        $this->assertFalse(Plugin::isLockedOut($firstCid, $ipHash));
        $this->assertFalse(Plugin::isLockedOut($secondCid, $ipHash));

        Plugin::recordFailure($firstCid, $ipHash, $settings);

        $this->assertTrue(Plugin::isLockedOut($firstCid, $ipHash));
        $this->assertFalse(Plugin::isLockedOut($secondCid, $ipHash));

        Plugin::clearAttempts($firstCid, $ipHash);
        $this->assertFalse(Plugin::isLockedOut($firstCid, $ipHash));
    }

    public function testLinksAndReverseManagement()
    {
        $firstCid = $this->insertContent('First');
        $secondCid = $this->insertContent('Second');
        $id = Plugin::createPassword('shared', 'secret', 0, 0, [$firstCid, $secondCid]);

        $passwords = Plugin::listPasswords();
        $this->assertCount(1, $passwords);
        $this->assertSame(2, (int) $passwords[0]['articleCount']);

        $articles = Plugin::listArticles();
        $this->assertCount(2, $articles);

        $this->assertCount(1, Plugin::linkedPasswords($firstCid));

        Plugin::unlink($id, $firstCid);
        $this->assertCount(0, Plugin::linkedPasswords($firstCid));
        $this->assertCount(1, Plugin::linkedPasswords($secondCid));

        Plugin::deletePassword($id);
        $this->assertCount(0, Plugin::linkedPasswords($secondCid));
        $this->assertNull(Plugin::passwordById($id));
    }

    public function testInvalidContentIsNotLinked()
    {
        $id = Plugin::createPassword('orphan', 'secret', 0, 0, [999999]);

        $this->assertGreaterThan(0, $id);
        $this->assertCount(0, Plugin::linkedPasswords(999999));

        $result = Plugin::cleanup();
        $this->assertGreaterThanOrEqual(1, $result['orphans']);
        $this->assertNull(Plugin::passwordById($id));
    }
}
