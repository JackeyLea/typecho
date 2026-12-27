<?php

namespace TypechoPlugin\VisitStats;

use DateTimeImmutable;
use DateTimeZone;
use Typecho\Date;
use Typecho\Db;
use Typecho\Plugin as TypechoPlugin;
use Typecho\Plugin\PluginInterface;
use Typecho\Request;
use Typecho\Widget\Helper\Form;
use Typecho\Widget\Helper\Form\Element\Radio;
use Utils\Helper;
use Widget\Archive;
use Widget\Options;
use Widget\User;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 站点访问统计：页面浏览量、独立访客、访问趋势、来源分析、文章发布与阅读日历。
 *
 * @package VisitStats
 * @author JackeyLea
 * @version 1.0.0
 * @link https://typecho.org
 */
class Plugin implements PluginInterface
{
    public const MAX_RANGE_DAYS = 3660;

    private const SEARCH_HOSTS = [
        'google.com', 'google.com.hk', 'bing.com', 'baidu.com', 'yandex.ru', 'yandex.com',
        'duckduckgo.com', 'sogou.com', 'so.com', 'yahoo.com', 'ecosia.org', 'naver.com',
        'qwant.com', 'startpage.com',
    ];

    private const SOCIAL_HOSTS = [
        'weibo.com', 'weixin.qq.com', 'wechat.com', 'qq.com', 'twitter.com', 'x.com', 't.co',
        'facebook.com', 'linkedin.com', 'reddit.com', 'zhihu.com', 'douban.com', 'bilibili.com',
        'instagram.com', 'pinterest.com', 'tiktok.com', 'douyin.com',
    ];

    public static function activate()
    {
        self::createTables();
        Helper::addPanel(3, 'VisitStats/panel.php', _t('访问统计'), _t('页面访问量、趋势与来源统计'), 'administrator');
        TypechoPlugin::factory(Archive::class)->beforeRender = __CLASS__ . '::onRender';
    }

    public static function deactivate()
    {
        Helper::removePanel(3, 'VisitStats/panel.php');
    }

    public static function config(Form $form)
    {
        $excludeAdmins = new Radio(
            'excludeAdmins',
            ['1' => _t('排除管理员'), '0' => _t('统计全部')],
            '1',
            _t('管理员访问')
        );
        $form->addInput($excludeAdmins);
    }

    public static function personalConfig(Form $form)
    {
    }

    /**
     * @return array{excludeAdmins: bool}
     */
    public static function settings(Options $options): array
    {
        try {
            $config = $options->plugin('VisitStats');
        } catch (\Typecho\Plugin\Exception $e) {
            $config = null;
        }

        return [
            'excludeAdmins' => null === $config || '0' !== (string) ($config->excludeAdmins ?? '1'),
        ];
    }

    public static function createTables()
    {
        $db = Db::get();
        $prefix = $db->getPrefix();
        $driver = $db->getAdapter()->getDriver();

        if ('mysql' === $driver) {
            $ddl = 'CREATE TABLE IF NOT EXISTS `' . $prefix . 'visitstats_visits` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `created` INT NOT NULL DEFAULT 0,
  `day` VARCHAR(10) NOT NULL DEFAULT \'\',
  `path` VARCHAR(255) NOT NULL DEFAULT \'/\',
  `pageType` VARCHAR(32) NOT NULL DEFAULT \'other\',
  `cid` INT NOT NULL DEFAULT 0,
  `visitorHash` VARCHAR(64) NOT NULL DEFAULT \'\',
  `referrerHost` VARCHAR(191) NOT NULL DEFAULT \'\',
  `referrerType` VARCHAR(16) NOT NULL DEFAULT \'direct\',
  PRIMARY KEY (`id`),
  KEY `visitstats_day` (`day`),
  KEY `visitstats_path` (`path`),
  KEY `visitstats_cid` (`cid`),
  KEY `visitstats_visitor` (`visitorHash`),
  KEY `visitstats_referrer` (`referrerHost`)
) DEFAULT CHARSET=utf8mb4';
        } elseif ('pgsql' === $driver) {
            $ddl = 'CREATE TABLE IF NOT EXISTS "' . $prefix . 'visitstats_visits" (
  "id" SERIAL PRIMARY KEY,
  "created" INT NOT NULL DEFAULT 0,
  "day" VARCHAR(10) NOT NULL DEFAULT \'\',
  "path" VARCHAR(255) NOT NULL DEFAULT \'/\',
  "pageType" VARCHAR(32) NOT NULL DEFAULT \'other\',
  "cid" INT NOT NULL DEFAULT 0,
  "visitorHash" VARCHAR(64) NOT NULL DEFAULT \'\',
  "referrerHost" VARCHAR(191) NOT NULL DEFAULT \'\',
  "referrerType" VARCHAR(16) NOT NULL DEFAULT \'direct\'
)';
        } else {
            $ddl = 'CREATE TABLE IF NOT EXISTS "' . $prefix . 'visitstats_visits" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "created" INTEGER NOT NULL DEFAULT 0,
  "day" VARCHAR(10) NOT NULL DEFAULT \'\',
  "path" VARCHAR(255) NOT NULL DEFAULT \'/\',
  "pageType" VARCHAR(32) NOT NULL DEFAULT \'other\',
  "cid" INTEGER NOT NULL DEFAULT 0,
  "visitorHash" VARCHAR(64) NOT NULL DEFAULT \'\',
  "referrerHost" VARCHAR(191) NOT NULL DEFAULT \'\',
  "referrerType" VARCHAR(16) NOT NULL DEFAULT \'direct\'
)';
        }

        $db->query($ddl, Db::WRITE);

        if ('pgsql' === $driver || 'sqlite' === $driver) {
            foreach ([
                'visitstats_day' => 'day',
                'visitstats_path' => 'path',
                'visitstats_cid' => 'cid',
                'visitstats_visitor' => 'visitorHash',
                'visitstats_referrer' => 'referrerHost',
            ] as $index => $column) {
                $db->query(
                    'CREATE INDEX IF NOT EXISTS "' . $prefix . $index . '" ON "'
                    . $prefix . 'visitstats_visits" ("' . $column . '")',
                    Db::WRITE
                );
            }
        }
    }

    public static function onRender($archive)
    {
        try {
            if (!$archive instanceof Archive) {
                return;
            }

            $request = Request::getInstance();
            if (!$request->isGet() || $archive->is('feed')) {
                return;
            }

            $options = Options::alloc();
            $settings = self::settings($options);
            if ($settings['excludeAdmins']) {
                $user = User::alloc();
                if ($user->hasLogin() && $user->pass('administrator', true)) {
                    return;
                }
            }

            $type = (string) $archive->getArchiveType();
            if ('front' === $type || 'index' === $type) {
                $type = 'index';
            } elseif ('' === $type) {
                $type = 'other';
            } elseif ('archive' === $type) {
                $type = '404';
            }

            $cid = in_array($type, ['post', 'page', 'attachment'], true) ? (int) $archive->cid : 0;
            $path = self::normalizePath((string) ($request->getRequestUri() ?: '/'));
            $siteHost = (string) parse_url((string) $options->siteUrl, PHP_URL_HOST);
            $referrer = self::classifyReferrer($request->getReferer(), $siteHost);
            $visitorHash = self::visitorHash($request->getIp(), (string) ($request->getAgent() ?? ''), (string) $options->secret);

            self::recordVisit(
                time(),
                $path,
                $type,
                $cid,
                $visitorHash,
                $referrer['host'],
                $referrer['type']
            );
        } catch (\Throwable $e) {
            return;
        }
    }

    public static function normalizePath(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || '' === $path) {
            return '/';
        }

        $path = preg_replace('#/{2,}#', '/', $path);
        if (!is_string($path) || '' === $path) {
            return '/';
        }

        return self::truncate($path, 255);
    }

    /**
     * @return array{host: string, type: string}
     */
    public static function classifyReferrer(?string $referrer, string $siteHost): array
    {
        $referrer = trim((string) $referrer);
        if ('' === $referrer) {
            return ['host' => '', 'type' => 'direct'];
        }

        $host = parse_url($referrer, PHP_URL_HOST);
        if (!is_string($host) || '' === $host) {
            $fallback = parse_url('http://' . $referrer, PHP_URL_HOST);
            $host = is_string($fallback) ? $fallback : '';
        }

        $host = strtolower((string) preg_replace('/^www\./i', '', trim($host)));
        $siteHost = strtolower((string) preg_replace('/^www\./i', '', trim($siteHost)));
        if ('' === $host || !preg_match('/^[a-z0-9.-]+$/', $host)) {
            return ['host' => '', 'type' => 'direct'];
        }

        if ('' !== $siteHost && $host === $siteHost) {
            return ['host' => self::truncate($host, 191), 'type' => 'internal'];
        }

        $type = 'external';
        if (self::hostMatches($host, self::SEARCH_HOSTS)) {
            $type = 'search';
        } elseif (self::hostMatches($host, self::SOCIAL_HOSTS)) {
            $type = 'social';
        }

        return ['host' => self::truncate($host, 191), 'type' => $type];
    }

    public static function visitorHash(string $ip, string $agent, string $secret): string
    {
        return hash('sha256', $ip . '|' . $agent . '|' . $secret);
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function normalizeRange(?string $start, ?string $end, ?string $today = null): array
    {
        $today = self::normalizeDay($today) ?? (new Date())->format('Y-m-d');
        $startDay = self::normalizeDay($start);
        $endDay = self::normalizeDay($end);

        if (null === $endDay) {
            $endDay = $today;
        }
        if (null === $startDay) {
            $startDay = self::shiftDay($endDay, -29);
        }

        if ($startDay > $endDay) {
            $swap = $startDay;
            $startDay = $endDay;
            $endDay = $swap;
        }

        if (self::daysBetween($startDay, $endDay) >= self::MAX_RANGE_DAYS) {
            $startDay = self::shiftDay($endDay, -(self::MAX_RANGE_DAYS - 1));
        }

        return [$startDay, $endDay];
    }

    public static function normalizeDay(?string $day): ?string
    {
        if (!is_string($day)) {
            return null;
        }

        $day = trim($day);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $matches)) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $date = (int) $matches[3];
        if (!checkdate($month, $date, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $date);
    }

    public static function shiftDay(string $day, int $delta): string
    {
        $date = new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone('UTC'));
        $modifier = ($delta >= 0 ? '+' : '') . $delta . ' days';
        return $date->modify($modifier)->format('Y-m-d');
    }

    public static function daysBetween(string $start, string $end): int
    {
        $startDate = new DateTimeImmutable($start . ' 00:00:00', new DateTimeZone('UTC'));
        $endDate = new DateTimeImmutable($end . ' 00:00:00', new DateTimeZone('UTC'));
        return (int) ($startDate->diff($endDate)->days);
    }

    /**
     * @return string[]
     */
    public static function dayList(string $start, string $end): array
    {
        $days = [];
        $count = self::daysBetween($start, $end);
        for ($i = 0; $i <= $count; $i++) {
            $days[] = self::shiftDay($start, $i);
        }
        return $days;
    }

    /**
     * @return array{0: int, 1: int}
     */
    public static function dayRangeBounds(string $start, string $end): array
    {
        $startDate = new DateTimeImmutable($start . ' 00:00:00', new DateTimeZone('UTC'));
        $endDate = (new DateTimeImmutable($end . ' 00:00:00', new DateTimeZone('UTC')))->modify('+1 day');
        $offset = Date::$timezoneOffset;
        return [$startDate->getTimestamp() - $offset, $endDate->getTimestamp() - $offset];
    }

    public static function recordVisit(
        int $timestamp,
        string $path,
        string $pageType,
        int $cid,
        string $visitorHash,
        string $referrerHost,
        string $referrerType
    ): void {
        $db = Db::get();
        $db->query($db->insert('table.visitstats_visits')->rows([
            'created' => $timestamp,
            'day' => (new Date($timestamp))->format('Y-m-d'),
            'path' => self::truncate($path, 255),
            'pageType' => self::truncate($pageType, 32),
            'cid' => max(0, $cid),
            'visitorHash' => self::truncate($visitorHash, 64),
            'referrerHost' => self::truncate($referrerHost, 191),
            'referrerType' => self::truncate($referrerType, 16),
        ]), Db::WRITE);
    }

    /**
     * @return array{views: int, visitors: int}
     */
    public static function totals(string $start, string $end): array
    {
        $db = Db::get();
        $row = $db->fetchRow($db->select(['COUNT(*)' => 'views'], ['COUNT(DISTINCT visitorHash)' => 'visitors'])
            ->from('table.visitstats_visits')
            ->where('day >= ? AND day <= ?', $start, $end));

        return [
            'views' => (int) ($row['views'] ?? 0),
            'visitors' => (int) ($row['visitors'] ?? 0),
        ];
    }

    /**
     * @return array<int, array{day: string, views: int, visitors: int}>
     */
    public static function dailyTrend(string $start, string $end): array
    {
        $db = Db::get();
        $rows = $db->fetchAll($db->select('day', ['COUNT(*)' => 'views'], ['COUNT(DISTINCT visitorHash)' => 'visitors'])
            ->from('table.visitstats_visits')
            ->where('day >= ? AND day <= ?', $start, $end)
            ->group('day'));

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['day']] = [
                'views' => (int) $row['views'],
                'visitors' => (int) $row['visitors'],
            ];
        }

        $trend = [];
        foreach (self::dayList($start, $end) as $day) {
            $trend[] = [
                'day' => $day,
                'views' => $map[$day]['views'] ?? 0,
                'visitors' => $map[$day]['visitors'] ?? 0,
            ];
        }

        return $trend;
    }

    /**
     * @return array{totalViews: int, uniqueVisitors: int, registeredUsers: int, pageCount: int,
     *     dayCount: int, avgDaily: float, maxDay: string, maxViews: int, minDay: string, minViews: int}
     */
    public static function summary(string $start, string $end): array
    {
        $totals = self::totals($start, $end);
        $daily = self::dailyTrend($start, $end);
        $pageRows = self::pageStats($start, $end);

        $dayCount = count($daily);
        $maxViewCount = -1;
        $minViewCount = PHP_INT_MAX;
        $maxDay = $start;
        $minDay = $start;
        foreach ($daily as $item) {
            if ($item['views'] > $maxViewCount) {
                $maxViewCount = $item['views'];
                $maxDay = $item['day'];
            }
            if ($item['views'] < $minViewCount) {
                $minViewCount = $item['views'];
                $minDay = $item['day'];
            }
        }

        return [
            'totalViews' => $totals['views'],
            'uniqueVisitors' => $totals['visitors'],
            'registeredUsers' => self::registeredUserCount(),
            'pageCount' => count($pageRows),
            'dayCount' => $dayCount,
            'avgDaily' => $dayCount > 0 ? $totals['views'] / $dayCount : 0.0,
            'maxDay' => $maxDay,
            'maxViews' => max(0, $maxViewCount),
            'minDay' => $minDay,
            'minViews' => $minViewCount === PHP_INT_MAX ? 0 : $minViewCount,
        ];
    }

    /**
     * @return array<int, array{path: string, pageType: string, cid: int, views: int, visitors: int}>
     */
    public static function pageStats(string $start, string $end): array
    {
        $db = Db::get();
        $rows = $db->fetchAll($db->select(
            'path',
            'pageType',
            ['MAX(cid)' => 'cid'],
            ['COUNT(*)' => 'views'],
            ['COUNT(DISTINCT visitorHash)' => 'visitors']
        )->from('table.visitstats_visits')
            ->where('day >= ? AND day <= ?', $start, $end)
            ->group('path, pageType'));

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'path' => (string) $row['path'],
                'pageType' => (string) $row['pageType'],
                'cid' => (int) ($row['cid'] ?? 0),
                'views' => (int) $row['views'],
                'visitors' => (int) $row['visitors'],
            ];
        }

        usort($result, function (array $a, array $b): int {
            return $b['views'] <=> $a['views'];
        });

        return $result;
    }

    /**
     * @return array<int, array{type: string, views: int, visitors: int}>
     */
    public static function referrerTypeStats(string $start, string $end): array
    {
        $db = Db::get();
        $rows = $db->fetchAll($db->select(
            'referrerType',
            ['COUNT(*)' => 'views'],
            ['COUNT(DISTINCT visitorHash)' => 'visitors']
        )->from('table.visitstats_visits')
            ->where('day >= ? AND day <= ?', $start, $end)
            ->group('referrerType'));

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'type' => (string) $row['referrerType'],
                'views' => (int) $row['views'],
                'visitors' => (int) $row['visitors'],
            ];
        }

        usort($result, function (array $a, array $b): int {
            return $b['views'] <=> $a['views'];
        });

        return $result;
    }

    /**
     * @return array<int, array{host: string, type: string, views: int, visitors: int}>
     */
    public static function referrerHostStats(string $start, string $end, int $limit = 50): array
    {
        $db = Db::get();
        $rows = $db->fetchAll($db->select(
            'referrerHost',
            ['MAX(referrerType)' => 'referrerType'],
            ['COUNT(*)' => 'views'],
            ['COUNT(DISTINCT visitorHash)' => 'visitors']
        )->from('table.visitstats_visits')
            ->where('day >= ? AND day <= ?', $start, $end)
            ->group('referrerHost'));

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'host' => (string) $row['referrerHost'],
                'type' => (string) ($row['referrerType'] ?? 'direct'),
                'views' => (int) $row['views'],
                'visitors' => (int) $row['visitors'],
            ];
        }

        usort($result, function (array $a, array $b): int {
            return $b['views'] <=> $a['views'];
        });

        return array_slice($result, 0, max(1, $limit));
    }

    /**
     * @return array<int, array{day: string, posts: int, views: int, visitors: int}>
     */
    public static function articleDaily(string $start, string $end): array
    {
        $db = Db::get();
        [$startTime, $endTime] = self::dayRangeBounds($start, $end);

        $posts = $db->fetchAll($db->select('cid', 'created')
            ->from('table.contents')
            ->where('type = ?', 'post')
            ->where('status = ?', 'publish')
            ->where('created >= ? AND created < ?', $startTime, $endTime));

        $publishedByDay = [];
        foreach ($posts as $post) {
            $day = (new Date((int) $post['created']))->format('Y-m-d');
            if ($day >= $start && $day <= $end) {
                $publishedByDay[$day] = ($publishedByDay[$day] ?? 0) + 1;
            }
        }

        $visitRows = $db->fetchAll($db->select('day', ['COUNT(*)' => 'views'], ['COUNT(DISTINCT visitorHash)' => 'visitors'])
            ->from('table.visitstats_visits')
            ->where('day >= ? AND day <= ?', $start, $end)
            ->where('pageType = ?', 'post')
            ->group('day'));

        $visitsByDay = [];
        foreach ($visitRows as $row) {
            $visitsByDay[(string) $row['day']] = [
                'views' => (int) $row['views'],
                'visitors' => (int) $row['visitors'],
            ];
        }

        $result = [];
        foreach (self::dayList($start, $end) as $day) {
            $result[] = [
                'day' => $day,
                'posts' => $publishedByDay[$day] ?? 0,
                'views' => $visitsByDay[$day]['views'] ?? 0,
                'visitors' => $visitsByDay[$day]['visitors'] ?? 0,
            ];
        }

        return $result;
    }

    /**
     * @return array<int, array{cid: int, title: string, created: int, views: int, visitors: int}>
     */
    public static function topArticles(string $start, string $end, int $limit = 20): array
    {
        $db = Db::get();
        $rows = $db->fetchAll($db->select(
            'cid',
            ['COUNT(*)' => 'views'],
            ['COUNT(DISTINCT visitorHash)' => 'visitors']
        )->from('table.visitstats_visits')
            ->where('day >= ? AND day <= ?', $start, $end)
            ->where('pageType = ?', 'post')
            ->where('cid > ?', 0)
            ->group('cid'));

        usort($rows, function (array $a, array $b): int {
            return (int) $b['views'] <=> (int) $a['views'];
        });
        $rows = array_slice($rows, 0, max(1, $limit));

        $cids = [];
        foreach ($rows as $row) {
            $cids[] = (int) $row['cid'];
        }
        if (empty($cids)) {
            return [];
        }

        $contents = $db->fetchAll($db->select('cid', 'title', 'created')
            ->from('table.contents')
            ->where('cid IN ?', $cids));
        $contentsByCid = [];
        foreach ($contents as $content) {
            $contentsByCid[(int) $content['cid']] = $content;
        }

        $result = [];
        foreach ($rows as $row) {
            $cid = (int) $row['cid'];
            if (!isset($contentsByCid[$cid])) {
                continue;
            }

            $result[] = [
                'cid' => $cid,
                'title' => (string) $contentsByCid[$cid]['title'],
                'created' => (int) $contentsByCid[$cid]['created'],
                'views' => (int) $row['views'],
                'visitors' => (int) $row['visitors'],
            ];
        }

        return $result;
    }

    public static function registeredUserCount(): int
    {
        $db = Db::get();
        $row = $db->fetchRow($db->select(['COUNT(*)' => 'total'])->from('table.users'));
        return (int) ($row['total'] ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildReport(string $start, string $end): array
    {
        return [
            'summary' => self::summary($start, $end),
            'daily' => self::dailyTrend($start, $end),
            'pages' => self::pageStats($start, $end),
            'referrerTypes' => self::referrerTypeStats($start, $end),
            'referrers' => self::referrerHostStats($start, $end),
            'articleDaily' => self::articleDaily($start, $end),
            'topArticles' => self::topArticles($start, $end),
        ];
    }

    private static function hostMatches(string $host, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($host === $needle || substr($host, -strlen('.' . $needle)) === '.' . $needle) {
                return true;
            }
        }
        return false;
    }

    private static function truncate(string $value, int $length): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $length, 'UTF-8');
        }
        return substr($value, 0, $length);
    }
}
