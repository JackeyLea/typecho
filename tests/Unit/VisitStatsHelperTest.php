<?php

use PHPUnit\Framework\TestCase;
use TypechoPlugin\VisitStats\Plugin;

final class VisitStatsHelperTest extends TestCase
{
    public function testClassifyReferrer(): void
    {
        $this->assertSame(['host' => '', 'type' => 'direct'], Plugin::classifyReferrer(null, 'example.com'));
        $this->assertSame(['host' => '', 'type' => 'direct'], Plugin::classifyReferrer('', 'example.com'));
        $this->assertSame(
            ['host' => 'example.com', 'type' => 'internal'],
            Plugin::classifyReferrer('https://www.example.com/post/1', 'example.com')
        );
        $this->assertSame(
            ['host' => 'google.com', 'type' => 'search'],
            Plugin::classifyReferrer('https://www.google.com/search?q=typecho', 'example.com')
        );
        $this->assertSame(
            ['host' => 'm.baidu.com', 'type' => 'search'],
            Plugin::classifyReferrer('https://m.baidu.com/s?wd=typecho', 'example.com')
        );
        $this->assertSame(
            ['host' => 'weibo.com', 'type' => 'social'],
            Plugin::classifyReferrer('http://weibo.com/u/1', 'example.com')
        );
        $this->assertSame(
            ['host' => 'news.example.org', 'type' => 'external'],
            Plugin::classifyReferrer('https://news.example.org/story', 'example.com')
        );
        $this->assertSame(
            ['host' => '', 'type' => 'direct'],
            Plugin::classifyReferrer('not a url', 'example.com')
        );
    }

    public function testVisitorHashIsDeterministicAndSalted(): void
    {
        $first = Plugin::visitorHash('127.0.0.1', 'Agent/1', 'secret-a');
        $same = Plugin::visitorHash('127.0.0.1', 'Agent/1', 'secret-a');
        $other = Plugin::visitorHash('127.0.0.1', 'Agent/1', 'secret-b');

        $this->assertSame($first, $same);
        $this->assertNotSame($first, $other);
        $this->assertSame(64, strlen($first));
        $this->assertStringNotContainsString('127.0.0.1', $first);
    }

    public function testNormalizePathDropsQueryAndDuplicateSlashes(): void
    {
        $this->assertSame('/post/1/', Plugin::normalizePath('/post/1/?utm_source=a'));
        $this->assertSame('/a/b/c', Plugin::normalizePath('/a///b/c'));
        $this->assertSame('/', Plugin::normalizePath(''));
        $this->assertSame('/', Plugin::normalizePath('?x=1'));
    }

    public function testNormalizeRangeDefaultsAndSwaps(): void
    {
        $this->assertSame(['2026-11-28', '2026-12-27'], Plugin::normalizeRange('', '', '2026-12-27'));
        $this->assertSame(['2026-11-21', '2026-12-20'], Plugin::normalizeRange('', '2026-12-20', '2026-12-27'));
        $this->assertSame(['2026-12-01', '2026-12-10'], Plugin::normalizeRange('2026-12-10', '2026-12-01', '2026-12-27'));
        $this->assertSame(['2026-11-28', '2026-12-27'], Plugin::normalizeRange('bad', '2026-12-27', '2026-12-27'));
        $this->assertSame(['2026-11-28', '2026-12-27'], Plugin::normalizeRange('2026-02-30', '2026-02-30', '2026-12-27'));
    }

    public function testNormalizeRangeCapsVeryLongSpans(): void
    {
        [$start, $end] = Plugin::normalizeRange('2000-01-01', '2026-12-27', '2026-12-27');

        $this->assertSame('2026-12-27', $end);
        $this->assertSame(Plugin::MAX_RANGE_DAYS - 1, Plugin::daysBetween($start, $end));
        $this->assertCount(Plugin::MAX_RANGE_DAYS, Plugin::dayList($start, $end));
    }

    public function testDayListAndShiftDay(): void
    {
        $this->assertSame('2026-12-31', Plugin::shiftDay('2026-12-30', 1));
        $this->assertSame('2026-11-30', Plugin::shiftDay('2026-12-01', -1));
        $this->assertSame(['2026-02-27', '2026-02-28', '2026-03-01'], Plugin::dayList('2026-02-27', '2026-03-01'));
    }
}
