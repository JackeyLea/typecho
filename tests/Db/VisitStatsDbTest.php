<?php

use Typecho\Date;
use Typecho\Db;
use TypechoPlugin\VisitStats\Plugin;

final class VisitStatsDbTest extends SqliteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Date::setTimezoneOffset(0);
        Plugin::createTables();
    }

    protected function tearDown(): void
    {
        Date::setTimezoneOffset(0);
        parent::tearDown();
    }

    private function addVisit(
        string $day,
        string $path,
        string $type = 'index',
        int $cid = 0,
        string $visitor = 'v1',
        string $host = '',
        string $refType = 'direct'
    ): void {
        $timestamp = strtotime($day . ' 12:00:00 UTC');
        Plugin::recordVisit($timestamp, $path, $type, $cid, $visitor, $host, $refType);
    }

    private function addPost(int $cid, string $title, string $createdDay, string $type = 'post', string $status = 'publish'): void
    {
        $this->db->query($this->db->insert('table.contents')->rows([
            'cid' => $cid,
            'title' => $title,
            'slug' => 'post-' . $cid,
            'created' => strtotime($createdDay . ' 12:00:00 UTC'),
            'modified' => strtotime($createdDay . ' 12:00:00 UTC'),
            'text' => 'body',
            'authorId' => 1,
            'type' => $type,
            'status' => $status,
            'allowComment' => '1',
            'allowPing' => '1',
            'allowFeed' => '1',
        ]), Db::WRITE);
    }

    private function addUser(int $uid, string $name): void
    {
        $this->db->query($this->db->insert('table.users')->rows([
            'uid' => $uid,
            'name' => $name,
            'password' => 'x',
            'mail' => $name . '@example.com',
            'screenName' => $name,
            'created' => 0,
            'activated' => 0,
            'logged' => 0,
            'group' => 'subscriber',
        ]), Db::WRITE);
    }

    public function testTotalsDailyTrendAndSummary(): void
    {
        $this->addVisit('2026-12-01', '/', 'index', 0, 'u1');
        $this->addVisit('2026-12-01', '/', 'index', 0, 'u2');
        $this->addVisit('2026-12-01', '/post/1/', 'post', 1, 'u1');
        $this->addVisit('2026-12-03', '/post/1/', 'post', 1, 'u2');
        $this->addVisit('2026-12-03', '/about/', 'page', 2, 'u3');
        $this->addVisit('2026-12-05', '/', 'index', 0, 'u1');
        $this->addUser(1, 'admin');
        $this->addUser(2, 'reader');

        $this->assertSame(['views' => 6, 'visitors' => 3], Plugin::totals('2026-12-01', '2026-12-05'));

        $trend = Plugin::dailyTrend('2026-12-01', '2026-12-05');
        $this->assertCount(5, $trend);
        $this->assertSame(['day' => '2026-12-01', 'views' => 3, 'visitors' => 2], $trend[0]);
        $this->assertSame(['day' => '2026-12-02', 'views' => 0, 'visitors' => 0], $trend[1]);
        $this->assertSame(['day' => '2026-12-03', 'views' => 2, 'visitors' => 2], $trend[2]);
        $this->assertSame(['day' => '2026-12-05', 'views' => 1, 'visitors' => 1], $trend[4]);

        $summary = Plugin::summary('2026-12-01', '2026-12-05');
        $this->assertSame(6, $summary['totalViews']);
        $this->assertSame(3, $summary['uniqueVisitors']);
        $this->assertSame(2, $summary['registeredUsers']);
        $this->assertSame(5, $summary['dayCount']);
        $this->assertSame(1.2, $summary['avgDaily']);
        $this->assertSame('2026-12-01', $summary['maxDay']);
        $this->assertSame(3, $summary['maxViews']);
        $this->assertSame('2026-12-02', $summary['minDay']);
        $this->assertSame(0, $summary['minViews']);
        $this->assertSame(3, $summary['pageCount']);
    }

    public function testPageStatsGroupsByPathAndCountsDistinctVisitors(): void
    {
        $this->addVisit('2026-12-01', '/', 'index', 0, 'u1');
        $this->addVisit('2026-12-01', '/', 'index', 0, 'u1');
        $this->addVisit('2026-12-02', '/', 'index', 0, 'u2');
        $this->addVisit('2026-12-01', '/post/1/', 'post', 1, 'u1');
        $this->addVisit('2026-12-01', '/post/1/', 'post', 1, 'u3');

        $rows = Plugin::pageStats('2026-12-01', '2026-12-02');

        $this->assertCount(2, $rows);
        $this->assertSame([
            'path' => '/',
            'pageType' => 'index',
            'cid' => 0,
            'views' => 3,
            'visitors' => 2,
        ], $rows[0]);
        $this->assertSame('/post/1/', $rows[1]['path']);
        $this->assertSame(2, $rows[1]['views']);
        $this->assertSame(2, $rows[1]['visitors']);
        $this->assertSame(1, $rows[1]['cid']);
    }

    public function testReferrerStats(): void
    {
        $this->addVisit('2026-12-01', '/', 'index', 0, 'u1');
        $this->addVisit('2026-12-01', '/', 'index', 0, 'u2', 'google.com', 'search');
        $this->addVisit('2026-12-01', '/', 'index', 0, 'u2', 'google.com', 'search');
        $this->addVisit('2026-12-02', '/', 'index', 0, 'u1', 'weibo.com', 'social');
        $this->addVisit('2026-12-02', '/', 'index', 0, 'u3', 'example.com', 'internal');
        $this->addVisit('2026-12-02', '/', 'index', 0, 'u4', 'news.example.org', 'external');

        $types = Plugin::referrerTypeStats('2026-12-01', '2026-12-02');
        $typeMap = [];
        foreach ($types as $row) {
            $typeMap[$row['type']] = $row;
        }
        $this->assertSame(2, $typeMap['search']['views']);
        $this->assertSame(1, $typeMap['search']['visitors']);
        $this->assertSame(1, $typeMap['direct']['views']);
        $this->assertSame(1, $typeMap['social']['views']);
        $this->assertSame(1, $typeMap['internal']['views']);
        $this->assertSame(1, $typeMap['external']['views']);

        $hosts = Plugin::referrerHostStats('2026-12-01', '2026-12-02');
        $this->assertSame('google.com', $hosts[0]['host']);
        $this->assertSame('search', $hosts[0]['type']);
        $this->assertSame(2, $hosts[0]['views']);
        $this->assertSame(1, $hosts[0]['visitors']);
    }

    public function testArticleDailyAndTopArticles(): void
    {
        $this->addPost(1, 'First', '2026-12-01');
        $this->addPost(2, 'Second', '2026-12-01');
        $this->addPost(3, 'Third', '2026-12-03');
        $this->addPost(4, 'Draft', '2026-12-02', 'post', 'draft');
        $this->addPost(5, 'Page', '2026-12-02', 'page', 'publish');

        $this->addVisit('2026-12-01', '/post/1/', 'post', 1, 'u1');
        $this->addVisit('2026-12-01', '/post/1/', 'post', 1, 'u2');
        $this->addVisit('2026-12-01', '/post/2/', 'post', 2, 'u1');
        $this->addVisit('2026-12-03', '/post/3/', 'post', 3, 'u3');
        $this->addVisit('2026-12-03', '/', 'index', 0, 'u3');

        $daily = Plugin::articleDaily('2026-12-01', '2026-12-03');
        $this->assertSame(['day' => '2026-12-01', 'posts' => 2, 'views' => 3, 'visitors' => 2], $daily[0]);
        $this->assertSame(['day' => '2026-12-02', 'posts' => 0, 'views' => 0, 'visitors' => 0], $daily[1]);
        $this->assertSame(['day' => '2026-12-03', 'posts' => 1, 'views' => 1, 'visitors' => 1], $daily[2]);

        $top = Plugin::topArticles('2026-12-01', '2026-12-03');
        $this->assertCount(3, $top);
        $this->assertSame(1, $top[0]['cid']);
        $this->assertSame('First', $top[0]['title']);
        $this->assertSame(2, $top[0]['views']);
        $this->assertSame(2, $top[0]['visitors']);
        $this->assertSame(2, $top[1]['cid']);

        $report = Plugin::buildReport('2026-12-01', '2026-12-03');
        $this->assertArrayHasKey('summary', $report);
        $this->assertArrayHasKey('daily', $report);
        $this->assertArrayHasKey('pages', $report);
        $this->assertArrayHasKey('referrerTypes', $report);
        $this->assertArrayHasKey('referrers', $report);
        $this->assertArrayHasKey('articleDaily', $report);
        $this->assertArrayHasKey('topArticles', $report);
    }
}
