<?php

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

use Typecho\Date;
use TypechoPlugin\VisitStats\Plugin;

if (!$user->pass('administrator', true)) {
    throw new \Typecho\Widget\Exception(_t('没有权限'), 403);
}

$panelUrl = $options->adminUrl . 'extending.php?panel=' . urlencode('VisitStats/panel.php');
$today = (new Date())->format('Y-m-d');
[$startDate, $endDate] = Plugin::normalizeRange(
    (string) $request->get('start', ''),
    (string) $request->get('end', ''),
    $today
);
$report = Plugin::buildReport($startDate, $endDate);
$summary = $report['summary'];
$daily = $report['daily'];
$pages = $report['pages'];
$referrerTypes = $report['referrerTypes'];
$referrers = $report['referrers'];
$articleDaily = $report['articleDaily'];
$topArticles = $report['topArticles'];

$e = function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$fmt = function (int $number): string {
    return number_format($number);
};
$pageTypeLabel = function (string $type): string {
    switch ($type) {
        case 'index':
            return _t('首页');
        case 'post':
            return _t('文章');
        case 'page':
            return _t('独立页面');
        case 'attachment':
            return _t('附件');
        case 'category':
            return _t('分类');
        case 'tag':
            return _t('标签');
        case 'author':
            return _t('作者');
        case 'date':
            return _t('日期归档');
        case 'search':
            return _t('搜索');
        case '404':
            return _t('404');
        default:
            return $type;
    }
};
$sourceLabel = function (string $type): string {
    switch ($type) {
        case 'direct':
            return _t('直接访问');
        case 'internal':
            return _t('站内跳转');
        case 'search':
            return _t('搜索引擎');
        case 'social':
            return _t('社交媒体');
        case 'external':
            return _t('外部链接');
        default:
            return $type;
    }
};

$presets = ['7' => _t('近 7 天'), '30' => _t('近 30 天'), '90' => _t('近 90 天'), '365' => _t('近 1 年')];

$maxSeries = 1;
foreach ($daily as $item) {
    $maxSeries = max($maxSeries, (int) $item['views'], (int) $item['visitors']);
}
$chartWidth = 920;
$chartHeight = 240;
$padLeft = 52;
$padRight = 18;
$padTop = 18;
$padBottom = 36;
$plotWidth = $chartWidth - $padLeft - $padRight;
$plotHeight = $chartHeight - $padTop - $padBottom;
$pointCount = max(1, count($daily));
$pointX = function (int $index) use ($pointCount, $padLeft, $plotWidth): float {
    if ($pointCount <= 1) {
        return $padLeft + $plotWidth / 2;
    }
    return $padLeft + ($index / ($pointCount - 1)) * $plotWidth;
};
$pointY = function (int $value) use ($maxSeries, $padTop, $plotHeight): float {
    return $padTop + (1 - ($value / $maxSeries)) * $plotHeight;
};
$pointsFor = function (string $field) use ($daily, $pointX, $pointY): string {
    $points = [];
    foreach ($daily as $index => $item) {
        $points[] = round($pointX($index), 2) . ',' . round($pointY((int) $item[$field]), 2);
    }
    return implode(' ', $points);
};
$viewPoints = $pointsFor('views');
$visitorPoints = $pointsFor('visitors');
$xLabels = [];
foreach ($daily as $index => $item) {
    $step = max(1, (int) ceil(count($daily) / 6));
    if (0 === $index % $step || count($daily) - 1 === $index) {
        $xLabels[] = ['x' => round($pointX($index), 2), 'label' => substr((string) $item['day'], 5)];
    }
}

$maxScore = 0;
foreach ($articleDaily as $item) {
    $score = (int) $item['views'] + (int) $item['posts'] * 5;
    $maxScore = max($maxScore, $score);
}
$heatOffset = (int) (new \DateTimeImmutable($startDate . ' 00:00:00', new \DateTimeZone('UTC')))->format('N') - 1;

include 'header.php';
include 'menu.php';
?>
<style>
    .vs-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin: 12px 0 18px; }
    .vs-toolbar .vs-presets { display: flex; flex-wrap: wrap; gap: 6px; }
    .vs-toolbar .vs-presets a { padding: 3px 9px; border: 1px solid #d9d9d9; border-radius: 3px; background: #fff; font-size: 12px; }
    .vs-toolbar label { font-size: 12px; color: #666; }
    .vs-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 22px; }
    .vs-card { background: #fff; border: 1px solid #e4e4e4; border-radius: 4px; padding: 12px 14px; }
    .vs-card .vs-card-title { color: #777; font-size: 12px; margin-bottom: 6px; }
    .vs-card .vs-card-value { font-size: 22px; line-height: 1.2; color: #222; font-weight: 600; }
    .vs-card .vs-card-sub { color: #999; font-size: 11px; margin-top: 4px; }
    .vs-section { background: #fff; border: 1px solid #e4e4e4; border-radius: 4px; padding: 16px; margin-bottom: 18px; }
    .vs-section h4 { margin: 0 0 12px; font-size: 14px; }
    .vs-chart { display: block; width: 100%; height: auto; border: 1px solid #f0f0f0; border-radius: 3px; background: #fff; }
    .vs-legend { display: flex; gap: 16px; font-size: 12px; color: #666; margin-top: 8px; }
    .vs-legend i { display: inline-block; width: 18px; height: 3px; vertical-align: middle; margin-right: 5px; }
    .vs-scroll { max-height: 320px; overflow: auto; }
    .vs-muted { color: #999; font-size: 12px; }
    .vs-heat-wrap { overflow-x: auto; padding-bottom: 4px; }
    .vs-heat-grid { display: grid; grid-template-rows: repeat(7, 14px); grid-auto-flow: column; gap: 3px; width: max-content; }
    .vs-heat { display: block; width: 14px; height: 14px; border-radius: 2px; background: #ebedf0; }
    .vs-heat-empty { background: transparent; }
    .vs-heat-0 { background: #ebedf0; }
    .vs-heat-1 { background: #c6e48b; }
    .vs-heat-2 { background: #7bc96f; }
    .vs-heat-3 { background: #239a3b; }
    .vs-heat-4 { background: #196127; }
    .vs-heat-legend { display: flex; align-items: center; gap: 4px; margin-top: 8px; font-size: 11px; color: #888; }
    .vs-table-code { font-family: monospace; word-break: break-all; }
</style>
<main class="main">
    <div class="body container">
        <?php include 'page-title.php'; ?>

        <div class="row typecho-page-main" role="main">
            <div class="col-mb-12">
                <form method="get" action="<?php echo $e($options->adminUrl . 'extending.php'); ?>" class="vs-toolbar">
                    <input type="hidden" name="panel" value="VisitStats/panel.php" />
                    <div class="vs-presets">
                        <?php foreach ($presets as $days => $label): ?>
                            <?php $presetStart = Plugin::shiftDay($today, -((int) $days - 1)); ?>
                            <a href="<?php echo $e($panelUrl . '&start=' . rawurlencode($presetStart) . '&end=' . rawurlencode($today)); ?>"><?php echo $e($label); ?></a>
                        <?php endforeach; ?>
                    </div>
                    <label for="vs-start"><?php _e('开始日期'); ?></label>
                    <input type="date" id="vs-start" name="start" value="<?php echo $e($startDate); ?>" />
                    <label for="vs-end"><?php _e('结束日期'); ?></label>
                    <input type="date" id="vs-end" name="end" value="<?php echo $e($endDate); ?>" />
                    <button type="submit" class="btn btn-s"><?php _e('查看'); ?></button>
                    <span class="vs-muted"><?php echo $e($startDate . ' ~ ' . $endDate); ?>（<?php echo (int) ($summary['dayCount'] ?? 0); ?> <?php _e('天'); ?>）</span>
                </form>

                <div class="vs-cards">
                    <div class="vs-card">
                        <div class="vs-card-title"><?php _e('总访问量'); ?></div>
                        <div class="vs-card-value"><?php echo $e($fmt((int) $summary['totalViews'])); ?></div>
                        <div class="vs-card-sub"><?php _e('所选时间段 PV'); ?></div>
                    </div>
                    <div class="vs-card">
                        <div class="vs-card-title"><?php _e('访客数'); ?></div>
                        <div class="vs-card-value"><?php echo $e($fmt((int) $summary['uniqueVisitors'])); ?></div>
                        <div class="vs-card-sub"><?php _e('所选时间段 UV'); ?></div>
                    </div>
                    <div class="vs-card">
                        <div class="vs-card-title"><?php _e('注册用户'); ?></div>
                        <div class="vs-card-value"><?php echo $e($fmt((int) $summary['registeredUsers'])); ?></div>
                        <div class="vs-card-sub"><?php _e('站点用户总数'); ?></div>
                    </div>
                    <div class="vs-card">
                        <div class="vs-card-title"><?php _e('日均访问量'); ?></div>
                        <div class="vs-card-value"><?php echo $e(number_format((float) $summary['avgDaily'], 1)); ?></div>
                        <div class="vs-card-sub"><?php _e('每天平均 PV'); ?></div>
                    </div>
                    <div class="vs-card">
                        <div class="vs-card-title"><?php _e('最高访问量'); ?></div>
                        <div class="vs-card-value"><?php echo $e($fmt((int) $summary['maxViews'])); ?></div>
                        <div class="vs-card-sub"><?php echo $e((string) $summary['maxDay']); ?></div>
                    </div>
                    <div class="vs-card">
                        <div class="vs-card-title"><?php _e('最低访问量'); ?></div>
                        <div class="vs-card-value"><?php echo $e($fmt((int) $summary['minViews'])); ?></div>
                        <div class="vs-card-sub"><?php echo $e((string) $summary['minDay']); ?></div>
                    </div>
                    <div class="vs-card">
                        <div class="vs-card-title"><?php _e('页面数'); ?></div>
                        <div class="vs-card-value"><?php echo $e($fmt((int) $summary['pageCount'])); ?></div>
                        <div class="vs-card-sub"><?php _e('有访问记录的页面'); ?></div>
                    </div>
                </div>

                <section class="vs-section">
                    <h4><?php _e('时间与访问量趋势'); ?></h4>
                    <svg class="vs-chart" viewBox="0 0 <?php echo $chartWidth; ?> <?php echo $chartHeight; ?>" role="img" aria-label="<?php _e('时间与访问量趋势'); ?>">
                        <?php for ($g = 0; $g <= 4; $g++): ?>
                            <?php $y = $padTop + ($plotHeight * $g / 4); $tick = (int) round($maxSeries * (4 - $g) / 4); ?>
                            <line x1="<?php echo $padLeft; ?>" y1="<?php echo round($y, 2); ?>" x2="<?php echo $chartWidth - $padRight; ?>" y2="<?php echo round($y, 2); ?>" stroke="#eeeeee" stroke-width="1" />
                            <text x="<?php echo $padLeft - 8; ?>" y="<?php echo round($y + 4, 2); ?>" text-anchor="end" font-size="11" fill="#999"><?php echo $e(number_format($tick)); ?></text>
                        <?php endfor; ?>
                        <polyline fill="none" stroke="#4f46e5" stroke-width="2" points="<?php echo $e($viewPoints); ?>" />
                        <polyline fill="none" stroke="#10b981" stroke-width="2" points="<?php echo $e($visitorPoints); ?>" />
                        <?php if (count($daily) <= 120): ?>
                            <?php foreach ($daily as $index => $item): ?>
                                <circle cx="<?php echo round($pointX($index), 2); ?>" cy="<?php echo round($pointY((int) $item['views']), 2); ?>" r="2.5" fill="#4f46e5">
                                    <title><?php echo $e($item['day'] . '：' . $item['views'] . ' 浏览'); ?></title>
                                </circle>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <?php foreach ($xLabels as $label): ?>
                            <text x="<?php echo $label['x']; ?>" y="<?php echo $chartHeight - 10; ?>" text-anchor="middle" font-size="10" fill="#999"><?php echo $e($label['label']); ?></text>
                        <?php endforeach; ?>
                    </svg>
                    <div class="vs-legend">
                        <span><i style="background:#4f46e5"></i><?php _e('访问量 PV'); ?></span>
                        <span><i style="background:#10b981"></i><?php _e('访客数 UV'); ?></span>
                    </div>
                </section>

                <section class="vs-section">
                    <h4><?php _e('每天访问量'); ?></h4>
                    <div class="vs-scroll">
                        <table class="typecho-list-table">
                            <thead>
                            <tr>
                                <th><?php _e('日期'); ?></th>
                                <th><?php _e('访问量'); ?></th>
                                <th><?php _e('访客数'); ?></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($daily as $item): ?>
                                <tr>
                                    <td><?php echo $e($item['day']); ?></td>
                                    <td><?php echo $e($fmt((int) $item['views'])); ?></td>
                                    <td><?php echo $e($fmt((int) $item['visitors'])); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="vs-section">
                    <h4><?php _e('文章发布与阅读日历'); ?></h4>
                    <div class="vs-heat-wrap">
                        <div class="vs-heat-grid">
                            <?php for ($i = 0; $i < $heatOffset; $i++): ?>
                                <span class="vs-heat vs-heat-empty"></span>
                            <?php endfor; ?>
                            <?php foreach ($articleDaily as $item): ?>
                                <?php
                                $score = (int) $item['views'] + (int) $item['posts'] * 5;
                                $level = 0;
                                if ($score > 0 && $maxScore > 0) {
                                    $level = min(4, max(1, (int) ceil($score / $maxScore * 4)));
                                }
                                $tip = _t('%s：发布 %d 篇文章，浏览 %d，访客 %d', $item['day'], $item['posts'], $item['views'], $item['visitors']);
                                ?>
                                <span class="vs-heat vs-heat-<?php echo $level; ?>" title="<?php echo $e($tip); ?>"></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="vs-heat-legend">
                        <span><?php _e('少'); ?></span>
                        <?php for ($level = 0; $level <= 4; $level++): ?>
                            <span class="vs-heat vs-heat-<?php echo $level; ?>"></span>
                        <?php endfor; ?>
                        <span><?php _e('多'); ?></span>
                    </div>
                    <div class="vs-scroll" style="margin-top:12px">
                        <table class="typecho-list-table">
                            <thead>
                            <tr>
                                <th><?php _e('日期'); ?></th>
                                <th><?php _e('发布文章数'); ?></th>
                                <th><?php _e('文章浏览量'); ?></th>
                                <th><?php _e('文章访客数'); ?></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach (array_reverse($articleDaily) as $item): ?>
                                <tr>
                                    <td><?php echo $e($item['day']); ?></td>
                                    <td><?php echo (int) $item['posts']; ?></td>
                                    <td><?php echo $e($fmt((int) $item['views'])); ?></td>
                                    <td><?php echo $e($fmt((int) $item['visitors'])); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="vs-section">
                    <h4><?php _e('每个页面的访问量'); ?></h4>
                    <?php if (empty($pages)): ?>
                        <p class="vs-muted"><?php _e('所选时间段暂无访问记录。'); ?></p>
                    <?php else: ?>
                        <div class="vs-scroll">
                            <table class="typecho-list-table">
                                <thead>
                                <tr>
                                    <th><?php _e('页面路径'); ?></th>
                                    <th><?php _e('类型'); ?></th>
                                    <th><?php _e('浏览量'); ?></th>
                                    <th><?php _e('访客数'); ?></th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($pages as $page): ?>
                                    <tr>
                                        <td class="vs-table-code"><?php echo $e($page['path']); ?></td>
                                        <td><?php echo $e($pageTypeLabel((string) $page['pageType'])); ?></td>
                                        <td><?php echo $e($fmt((int) $page['views'])); ?></td>
                                        <td><?php echo $e($fmt((int) $page['visitors'])); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="vs-section">
                    <h4><?php _e('用户来源'); ?></h4>
                    <?php if (empty($referrerTypes)): ?>
                        <p class="vs-muted"><?php _e('所选时间段暂无来源记录。'); ?></p>
                    <?php else: ?>
                        <table class="typecho-list-table" style="margin-bottom:12px">
                            <thead>
                            <tr>
                                <th><?php _e('来源类型'); ?></th>
                                <th><?php _e('浏览量'); ?></th>
                                <th><?php _e('访客数'); ?></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($referrerTypes as $item): ?>
                                <tr>
                                    <td><?php echo $e($sourceLabel((string) $item['type'])); ?></td>
                                    <td><?php echo $e($fmt((int) $item['views'])); ?></td>
                                    <td><?php echo $e($fmt((int) $item['visitors'])); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <div class="vs-scroll">
                            <table class="typecho-list-table">
                                <thead>
                                <tr>
                                    <th><?php _e('来源域名'); ?></th>
                                    <th><?php _e('来源类型'); ?></th>
                                    <th><?php _e('浏览量'); ?></th>
                                    <th><?php _e('访客数'); ?></th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($referrers as $item): ?>
                                    <tr>
                                        <td><?php echo '' === $item['host'] ? '<span class="vs-muted">' . $e($sourceLabel((string) $item['type'])) . '</span>' : $e($item['host']); ?></td>
                                        <td><?php echo $e($sourceLabel((string) $item['type'])); ?></td>
                                        <td><?php echo $e($fmt((int) $item['views'])); ?></td>
                                        <td><?php echo $e($fmt((int) $item['visitors'])); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="vs-section">
                    <h4><?php _e('文章访问排行'); ?></h4>
                    <?php if (empty($topArticles)): ?>
                        <p class="vs-muted"><?php _e('所选时间段暂无文章访问记录。'); ?></p>
                    <?php else: ?>
                        <div class="vs-scroll">
                            <table class="typecho-list-table">
                                <thead>
                                <tr>
                                    <th><?php _e('文章标题'); ?></th>
                                    <th><?php _e('发布日期'); ?></th>
                                    <th><?php _e('浏览量'); ?></th>
                                    <th><?php _e('访客数'); ?></th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($topArticles as $article): ?>
                                    <tr>
                                        <td>
                                            <a href="<?php echo $e($options->adminUrl . 'write-post.php?cid=' . $article['cid']); ?>"><?php echo $e($article['title']); ?></a>
                                        </td>
                                        <td><?php echo $e((new Date($article['created']))->format('Y-m-d')); ?></td>
                                        <td><?php echo $e($fmt((int) $article['views'])); ?></td>
                                        <td><?php echo $e($fmt((int) $article['visitors'])); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </div>
</main>
<?php
include 'copyright.php';
include 'common-js.php';
include 'footer.php';
