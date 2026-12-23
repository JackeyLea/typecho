<?php

namespace TypechoPlugin\ArticlePassword;

use Typecho\Common;
use Typecho\Cookie;
use Typecho\Db;
use Typecho\Plugin as TypechoPlugin;
use Typecho\Plugin\PluginInterface;
use Typecho\Request;
use Typecho\Widget\Helper\Form;
use Typecho\Widget\Helper\Form\Element\Number;
use Utils\Helper;
use Widget\Base\Contents as BaseContents;
use Widget\Contents\Page\Edit as PageEdit;
use Widget\Contents\Post\Edit as PostEdit;
use Widget\Options;
use Widget\User;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 文章访问密码：纯插件实现，不修改核心。
 *
 * - 每个密码独立维护关联文章、查看次数、到期时间与状态。
 * - 一个密码可关联多篇文章，一篇文章可关联多个密码。
 * - 密码验证成功按文章保持 24 小时会话；24 小时后重新输入并追加一次查看次数。
 * - 同一文章 + 访客 IP 连续 5 次错误密码锁定该文章 24 小时。
 * - 禁用插件后回调全部移除，文章回到原框架行为（公开）。
 *
 * @package ArticlePassword
 * @author JackeyLea
 * @version 1.0.0
 * @link https://typecho.org
 */
class Plugin implements PluginInterface
{
    public const SESSION_HOURS = 24;
    public const MAX_FAILURES = 5;
    public const LOCKOUT_HOURS = 24;
    public const EXCERPT_LENGTH = 160;

    private const PLACEHOLDER = '<!--article-password-locked-->';

    private static bool $mapLoaded = false;

    /** @var array<int, array<int, array>> cid => password rows */
    private static array $passwordsByCid = [];

    /** @var array<int, string> cid => 原始 text */
    private static array $realText = [];

    public static function activate()
    {
        self::createTables();

        Helper::addAction('articlepassword', '\TypechoPlugin\ArticlePassword\Action');
        Helper::addPanel(3, 'ArticlePassword/panel.php', _t('访问密码'), _t('管理文章访问密码'), 'administrator');

        TypechoPlugin::factory(BaseContents::class)->filter_99 = __CLASS__ . '::filterRow';
        TypechoPlugin::factory(BaseContents::class)->contentEx_99 = __CLASS__ . '::contentEx';
        TypechoPlugin::factory(BaseContents::class)->excerptEx_99 = __CLASS__ . '::excerptEx';

        TypechoPlugin::factory('admin/write-post.php')->advanceOption = __CLASS__ . '::writeOption';
        TypechoPlugin::factory('admin/write-page.php')->advanceOption = __CLASS__ . '::writeOption';

        TypechoPlugin::factory(PostEdit::class)->finishPublish = __CLASS__ . '::finishPublish';
        TypechoPlugin::factory(PageEdit::class)->finishPublish = __CLASS__ . '::finishPublish';
        TypechoPlugin::factory(PostEdit::class)->delete = __CLASS__ . '::deleteContent';
        TypechoPlugin::factory(PageEdit::class)->delete = __CLASS__ . '::deleteContent';
    }

    public static function deactivate()
    {
        Helper::removeAction('articlepassword');
        Helper::removePanel(3, 'ArticlePassword/panel.php');
        self::resetCache();
    }

    public static function config(Form $form)
    {
        $form->addInput(new Number('sessionHours', null, self::SESSION_HOURS, _t('会话有效期（小时）')));
        $form->addInput(new Number('maxFailures', null, self::MAX_FAILURES, _t('连续错误次数上限')));
        $form->addInput(new Number('lockoutHours', null, self::LOCKOUT_HOURS, _t('错误锁定时间（小时）')));
        $form->addInput(new Number('excerptLength', null, self::EXCERPT_LENGTH, _t('摘要长度（字符）')));
    }

    public static function personalConfig(Form $form)
    {
    }

    /**
     * @return array{sessionHours:int, maxFailures:int, lockoutHours:int, excerptLength:int}
     */
    public static function settings(Options $options): array
    {
        try {
            $config = $options->plugin('ArticlePassword');
        } catch (\Typecho\Plugin\Exception $e) {
            $config = null;
        }

        $sessionHours = $config ? $config->sessionHours : null;
        $maxFailures = $config ? $config->maxFailures : null;
        $lockoutHours = $config ? $config->lockoutHours : null;
        $excerptLength = $config ? $config->excerptLength : null;

        return [
            'sessionHours' => max(1, (int) ($sessionHours ?? self::SESSION_HOURS)),
            'maxFailures' => max(1, (int) ($maxFailures ?? self::MAX_FAILURES)),
            'lockoutHours' => max(1, (int) ($lockoutHours ?? self::LOCKOUT_HOURS)),
            'excerptLength' => max(1, (int) ($excerptLength ?? self::EXCERPT_LENGTH)),
        ];
    }

    public static function resetCache()
    {
        self::$mapLoaded = false;
        self::$passwordsByCid = [];
        self::$realText = [];
    }

    // ---------------------------------------------------------------------
    // 数据库结构
    // ---------------------------------------------------------------------

    public static function createTables()
    {
        $db = Db::get();
        $prefix = $db->getPrefix();
        $driver = $db->getAdapter()->getDriver();

        if ('mysql' === $driver) {
            $passwords = 'CREATE TABLE IF NOT EXISTS `' . $prefix . 'article_passwords` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(64) DEFAULT NULL,
  `passwordHash` VARCHAR(255) NOT NULL,
  `maxViews` INT NOT NULL DEFAULT 0,
  `views` INT NOT NULL DEFAULT 0,
  `expiresAt` INT NOT NULL DEFAULT 0,
  `status` VARCHAR(16) NOT NULL DEFAULT \'active\',
  `created` INT NOT NULL DEFAULT 0,
  `updated` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) DEFAULT CHARSET=utf8mb4';

            $links = 'CREATE TABLE IF NOT EXISTS `' . $prefix . 'article_password_links` (
  `passwordId` INT NOT NULL,
  `cid` INT NOT NULL,
  `created` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`passwordId`, `cid`),
  KEY `cid` (`cid`)
) DEFAULT CHARSET=utf8mb4';

            $attempts = 'CREATE TABLE IF NOT EXISTS `' . $prefix . 'article_password_attempts` (
  `cid` INT NOT NULL,
  `ipHash` VARCHAR(64) NOT NULL,
  `attempts` INT NOT NULL DEFAULT 0,
  `lockedUntil` INT NOT NULL DEFAULT 0,
  `updated` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`cid`, `ipHash`),
  KEY `lockedUntil` (`lockedUntil`)
) DEFAULT CHARSET=utf8mb4';
        } elseif ('pgsql' === $driver) {
            $passwords = 'CREATE TABLE IF NOT EXISTS "' . $prefix . 'article_passwords" (
  "id" SERIAL PRIMARY KEY,
  "name" VARCHAR(64) DEFAULT NULL,
  "passwordHash" VARCHAR(255) NOT NULL,
  "maxViews" INT NOT NULL DEFAULT 0,
  "views" INT NOT NULL DEFAULT 0,
  "expiresAt" INT NOT NULL DEFAULT 0,
  "status" VARCHAR(16) NOT NULL DEFAULT \'active\',
  "created" INT NOT NULL DEFAULT 0,
  "updated" INT NOT NULL DEFAULT 0
)';

            $links = 'CREATE TABLE IF NOT EXISTS "' . $prefix . 'article_password_links" (
  "passwordId" INT NOT NULL,
  "cid" INT NOT NULL,
  "created" INT NOT NULL DEFAULT 0,
  PRIMARY KEY ("passwordId", "cid")
)';

            $attempts = 'CREATE TABLE IF NOT EXISTS "' . $prefix . 'article_password_attempts" (
  "cid" INT NOT NULL,
  "ipHash" VARCHAR(64) NOT NULL,
  "attempts" INT NOT NULL DEFAULT 0,
  "lockedUntil" INT NOT NULL DEFAULT 0,
  "updated" INT NOT NULL DEFAULT 0,
  PRIMARY KEY ("cid", "ipHash")
)';
        } else {
            $passwords = 'CREATE TABLE IF NOT EXISTS "' . $prefix . 'article_passwords" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "name" VARCHAR(64) DEFAULT NULL,
  "passwordHash" VARCHAR(255) NOT NULL,
  "maxViews" INTEGER NOT NULL DEFAULT 0,
  "views" INTEGER NOT NULL DEFAULT 0,
  "expiresAt" INTEGER NOT NULL DEFAULT 0,
  "status" VARCHAR(16) NOT NULL DEFAULT \'active\',
  "created" INTEGER NOT NULL DEFAULT 0,
  "updated" INTEGER NOT NULL DEFAULT 0
)';

            $links = 'CREATE TABLE IF NOT EXISTS "' . $prefix . 'article_password_links" (
  "passwordId" INTEGER NOT NULL,
  "cid" INTEGER NOT NULL,
  "created" INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY ("passwordId", "cid")
)';

            $attempts = 'CREATE TABLE IF NOT EXISTS "' . $prefix . 'article_password_attempts" (
  "cid" INTEGER NOT NULL,
  "ipHash" VARCHAR(64) NOT NULL,
  "attempts" INTEGER NOT NULL DEFAULT 0,
  "lockedUntil" INTEGER NOT NULL DEFAULT 0,
  "updated" INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY ("cid", "ipHash")
)';
        }

        $db->query($passwords, Db::WRITE);
        $db->query($links, Db::WRITE);
        $db->query($attempts, Db::WRITE);

        if ('pgsql' === $driver || 'sqlite' === $driver) {
            $db->query(
                'CREATE INDEX IF NOT EXISTS "' . $prefix . 'ap_links_cid" ON "' . $prefix . 'article_password_links" ("cid")',
                Db::WRITE
            );
            $db->query(
                'CREATE INDEX IF NOT EXISTS "' . $prefix . 'ap_attempts_locked" ON "'
                . $prefix . 'article_password_attempts" ("lockedUntil")',
                Db::WRITE
            );
        }
    }

    // ---------------------------------------------------------------------
    // 缓存与查询
    // ---------------------------------------------------------------------

    private static function loadMap()
    {
        if (self::$mapLoaded) {
            return;
        }

        self::$mapLoaded = true;

        try {
            $db = Db::get();
            $passwords = $db->fetchAll($db->select()->from('table.article_passwords'));
            $links = $db->fetchAll($db->select('passwordId', 'cid')->from('table.article_password_links'));
        } catch (\Typecho\Db\Exception $e) {
            return;
        }

        $byId = [];
        foreach ($passwords as $password) {
            $byId[(int) $password['id']] = $password;
        }

        foreach ($links as $link) {
            $passwordId = (int) $link['passwordId'];
            $cid = (int) $link['cid'];

            if (isset($byId[$passwordId])) {
                self::$passwordsByCid[$cid][] = $byId[$passwordId];
            }
        }
    }

    /**
     * @return array<int, array>
     */
    public static function passwordsForCid(int $cid): array
    {
        self::loadMap();
        return self::$passwordsByCid[$cid] ?? [];
    }

    /**
     * @return array<int, array>
     */
    public static function linkedPasswords(int $cid): array
    {
        return self::passwordsForCid($cid);
    }

    public static function passwordById(int $id): ?array
    {
        $db = Db::get();
        $row = $db->fetchRow($db->select()->from('table.article_passwords')->where('id = ?', $id)->limit(1));
        return $row ?: null;
    }

    // ---------------------------------------------------------------------
    // 密码状态与校验
    // ---------------------------------------------------------------------

    public static function verifyPassword(array $password, string $plain): bool
    {
        return password_verify($plain, (string) ($password['passwordHash'] ?? ''));
    }

    public static function isUsable(array $password, int $now): bool
    {
        if ('active' !== (string) ($password['status'] ?? 'active')) {
            return false;
        }

        $expiresAt = (int) ($password['expiresAt'] ?? 0);
        if ($expiresAt > 0 && $now >= $expiresAt) {
            return false;
        }

        $maxViews = (int) ($password['maxViews'] ?? 0);
        $views = (int) ($password['views'] ?? 0);

        return !($maxViews > 0 && $views >= $maxViews);
    }

    public static function stateOf(array $password, int $now): string
    {
        if ('active' !== (string) ($password['status'] ?? 'active')) {
            return 'revoked';
        }

        $expiresAt = (int) ($password['expiresAt'] ?? 0);
        if ($expiresAt > 0 && $now >= $expiresAt) {
            return 'expired';
        }

        $maxViews = (int) ($password['maxViews'] ?? 0);
        $views = (int) ($password['views'] ?? 0);

        if ($maxViews > 0 && $views >= $maxViews) {
            return 'exhausted';
        }

        return 'active';
    }

    /**
     * 成功输入一次：views + 1；达到上限则注销。
     *
     * @return array|null 更新后的密码行；不可用返回 null
     */
    public static function consumePassword(int $id, int $now): ?array
    {
        $password = self::passwordById($id);

        if (!$password || !self::isUsable($password, $now)) {
            return null;
        }

        $views = (int) $password['views'] + 1;
        $maxViews = (int) $password['maxViews'];
        $status = $password['status'];

        if ($maxViews > 0 && $views >= $maxViews) {
            $status = 'revoked';
        }

        $db = Db::get();
        $db->query($db->update('table.article_passwords')->rows([
            'views' => $views,
            'status' => $status,
            'updated' => $now,
        ])->where('id = ?', $id), Db::WRITE);

        self::resetCache();

        return array_merge($password, [
            'views' => $views,
            'status' => $status,
            'updated' => $now,
        ]);
    }

    // ---------------------------------------------------------------------
    // 会话与 CSRF
    // ---------------------------------------------------------------------

    public static function cookieName(int $cid): string
    {
        return 'article_password_' . $cid;
    }

    public static function sessionToken(int $cid, int $passwordId, int $expires, string $secret): string
    {
        $payload = $cid . '|' . $passwordId . '|' . $expires;
        return bin2hex($payload) . '.' . hash_hmac('sha256', $payload, $secret);
    }

    public static function sessionValid(?string $token, int $cid, string $secret, int $now): bool
    {
        if (null === $token || '' === $token || false === strpos($token, '.')) {
            return false;
        }

        [$body, $signature] = explode('.', $token, 2);
        $payload = @hex2bin($body);

        if (false === $payload) {
            return false;
        }

        if (!hash_equals(hash_hmac('sha256', $payload, $secret), $signature)) {
            return false;
        }

        $parts = explode('|', $payload);

        if (3 !== count($parts)) {
            return false;
        }

        return (int) $parts[0] === $cid && (int) $parts[2] > $now;
    }

    public static function csrfToken(int $cid, string $secret): string
    {
        return hash_hmac('sha256', 'article-password|' . $cid, $secret);
    }

    public static function ipHash(string $ip, string $secret): string
    {
        return hash_hmac('sha256', 'ip|' . $ip, $secret);
    }

    private static function hasSession(int $cid): bool
    {
        $options = Options::alloc();
        return self::sessionValid(
            Cookie::get(self::cookieName($cid)),
            $cid,
            (string) $options->secret,
            time()
        );
    }

    // ---------------------------------------------------------------------
    // 错误次数与锁定
    // ---------------------------------------------------------------------

    public static function getAttempt(int $cid, string $ipHash): ?array
    {
        try {
            $db = Db::get();
            $row = $db->fetchRow($db->select()->from('table.article_password_attempts')
                ->where('cid = ? AND ipHash = ?', $cid, $ipHash)->limit(1));
            return $row ?: null;
        } catch (\Typecho\Db\Exception $e) {
            return null;
        }
    }

    public static function isLockedOut(int $cid, string $ipHash, ?int $now = null): bool
    {
        $now = $now ?? time();
        $row = self::getAttempt($cid, $ipHash);

        return null !== $row && (int) $row['lockedUntil'] > $now;
    }

    public static function recordFailure(int $cid, string $ipHash, array $settings, ?int $now = null)
    {
        $now = $now ?? time();
        $row = self::getAttempt($cid, $ipHash);
        $db = Db::get();

        if (null === $row) {
            $attempts = 1;
        } else {
            $attempts = (int) $row['attempts'];
            $wasLocked = (int) $row['lockedUntil'] > 0 && (int) $row['lockedUntil'] <= $now;
            $stale = (int) $row['updated'] > 0 && (int) $row['updated'] < $now - 86400;

            if ($wasLocked || $stale) {
                $attempts = 0;
            }
            $attempts++;
        }

        $lockedUntil = $attempts >= (int) $settings['maxFailures']
            ? $now + (int) $settings['lockoutHours'] * 3600
            : 0;

        if (null === $row) {
            $db->query($db->insert('table.article_password_attempts')->rows([
                'cid' => $cid,
                'ipHash' => $ipHash,
                'attempts' => $attempts,
                'lockedUntil' => $lockedUntil,
                'updated' => $now,
            ]), Db::WRITE);
        } else {
            $db->query($db->update('table.article_password_attempts')->rows([
                'attempts' => $attempts,
                'lockedUntil' => $lockedUntil,
                'updated' => $now,
            ])->where('cid = ? AND ipHash = ?', $cid, $ipHash), Db::WRITE);
        }
    }

    public static function clearAttempts(int $cid, string $ipHash)
    {
        $db = Db::get();
        $db->query($db->delete('table.article_password_attempts')
            ->where('cid = ? AND ipHash = ?', $cid, $ipHash), Db::WRITE);
    }

    // ---------------------------------------------------------------------
    // 内容门禁
    // ---------------------------------------------------------------------

    public static function filterRow(array $row, $widget): array
    {
        if (!isset($row['type']) || !in_array($row['type'], ['post', 'page'], true)) {
            return $row;
        }

        $cid = (int) ($row['cid'] ?? 0);

        if ($cid <= 0 || !empty($row['password'])) {
            return $row;
        }

        if (!array_key_exists('text', $row)) {
            return $row;
        }

        if (empty(self::passwordsForCid($cid)) || self::isPrivileged($widget) || self::hasSession($cid)) {
            return $row;
        }

        self::$realText[$cid] = (string) ($row['text'] ?? '');
        $row['text'] = self::PLACEHOLDER;

        return $row;
    }

    public static function contentEx($content, $widget)
    {
        if (!isset($widget->cid) || !empty($widget->password)) {
            return $content;
        }

        $cid = (int) $widget->cid;
        $passwords = self::passwordsForCid($cid);

        if (empty($passwords)) {
            return $content;
        }

        $isSingle = method_exists($widget, 'is') && $widget->is('single');

        if (!$isSingle) {
            return self::excerptHtml($cid, $widget);
        }

        if (self::isPrivileged($widget) || self::hasSession($cid)) {
            return $content;
        }

        $options = Options::alloc();
        $settings = self::settings($options);
        $ipHash = self::ipHash(Request::getInstance()->getIp(), (string) $options->secret);

        if (self::isLockedOut($cid, $ipHash)) {
            return self::messageHtml(_t('该页面已锁定，请 %d 小时后再试', $settings['lockoutHours']));
        }

        $usable = [];
        foreach ($passwords as $password) {
            if (self::isUsable($password, time())) {
                $usable[] = $password;
            }
        }

        if (empty($usable)) {
            return self::messageHtml(self::unavailableMessage($passwords));
        }

        return self::formHtml($cid, (string) $widget->permalink, $options);
    }

    public static function excerptEx($excerpt, $widget)
    {
        if (!isset($widget->cid) || !empty($widget->password)) {
            return $excerpt;
        }

        $cid = (int) $widget->cid;

        if (empty(self::passwordsForCid($cid)) || self::isPrivileged($widget)) {
            return $excerpt;
        }

        return self::excerptHtml($cid, $widget);
    }

    private static function isPrivileged($widget): bool
    {
        $user = User::alloc();

        if ($user->pass('editor', true)) {
            return true;
        }

        return $user->hasLogin()
            && isset($widget->authorId)
            && (int) $user->uid === (int) $widget->authorId;
    }

    private static function excerptHtml(int $cid, $widget): string
    {
        $text = self::$realText[$cid] ?? (string) ($widget->text ?? '');
        $settings = self::settings(Options::alloc());
        $excerpt = self::excerptFromText($text, $settings['excerptLength']);

        if ('' === $excerpt) {
            return '';
        }

        return '<p class="article-password-excerpt">'
            . htmlspecialchars($excerpt, ENT_QUOTES, 'UTF-8')
            . '</p>';
    }

    public static function excerptFromText(string $text, int $length): string
    {
        if (0 === strpos($text, '<!--markdown-->')) {
            $text = substr($text, 15);
        }

        $parts = explode('<!--more-->', $text, 2);
        $text = strip_tags($parts[0]);
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = trim($text === null ? '' : $text);

        return '' === $text ? '' : Common::subStr($text, 0, max(1, $length));
    }

    private static function unavailableMessage(array $passwords): string
    {
        $now = time();
        $states = [];

        foreach ($passwords as $password) {
            $states[] = self::stateOf($password, $now);
        }

        if (!in_array('active', $states, true) && in_array('expired', $states, true)) {
            return _t('访问密码已过期，无法继续访问');
        }

        if (in_array('exhausted', $states, true) || in_array('revoked', $states, true)) {
            return _t('访问密码已注销或访问次数已达上限，无法继续访问');
        }

        return _t('访问密码不可用，无法继续访问');
    }

    private static function messageHtml(string $message): string
    {
        return '<div class="protected article-password-message"><p class="word">'
            . htmlspecialchars($message, ENT_QUOTES, 'UTF-8')
            . '</p></div>';
    }

    private static function formHtml(int $cid, string $permalink, Options $options): string
    {
        $action = Common::url('/action/articlepassword', $options->index);
        $csrf = self::csrfToken($cid, (string) $options->secret);
        $error = Request::getInstance()->get('ap_error')
            ? '<p class="word">' . _t('密码错误，请重试') . '</p>'
            : '';

        return $error
            . '<form class="protected article-password-form" action="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8')
            . '" method="post">'
            . '<p class="word">' . _t('请输入访问密码') . '</p>'
            . '<p><input type="password" class="text" name="articlePassword" autocomplete="off" required />'
            . '<input type="hidden" name="cid" value="' . $cid . '" />'
            . '<input type="hidden" name="_ap" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '" />'
            . '<input type="hidden" name="return" value="'
            . htmlspecialchars($permalink, ENT_QUOTES, 'UTF-8') . '" />'
            . '<input type="submit" class="submit" value="' . _t('提交') . '" /></p>'
            . '</form>';
    }

    // ---------------------------------------------------------------------
    // 后台写作
    // ---------------------------------------------------------------------

    public static function writeOption($post)
    {
        $cid = (int) ($post->cid ?? 0);
        $options = Options::alloc();
        $panelUrl = $options->adminUrl . 'extending.php?panel=' . urlencode('ArticlePassword/panel.php');

        echo '<section class="typecho-post-option article-password-option">';
        echo '<label class="typecho-label">' . _t('访问密码') . '</label>';

        if (!empty($post->password)) {
            echo '<p class="description">'
                . _t('本文已使用核心密码，ArticlePassword 不会接管。')
                . '</p></section>';
            return;
        }

        if ($cid > 0) {
            $links = self::passwordsForCid($cid);
            if (!empty($links)) {
                echo '<p class="description">'
                    . _t('本文已有 %d 个访问密码，', count($links))
                    . '<a href="' . htmlspecialchars($panelUrl . '&tab=articles&cid=' . $cid, ENT_QUOTES, 'UTF-8')
                    . '">' . _t('前往管理') . '</a></p>';
            }
        }

        echo '<p><input type="text" name="articlePasswordNew" class="text-s w-100" autocomplete="off" placeholder="'
            . _t('新密码（留空不新增）') . '" /></p>';
        echo '<p class="description">'
            . _t('查看次数') . ' <input type="number" name="articlePasswordMaxViews" value="0" min="0" class="text-s" /> '
            . _t('（0 表示不限）') . '<br />'
            . _t('有效天数') . ' <input type="number" name="articlePasswordValidDays" value="0" min="0" class="text-s" /> '
            . _t('（0 表示永久）')
            . '</p>';
        echo '</section>';
    }

    public static function finishPublish(array $contents, $edit)
    {
        $plain = trim((string) $edit->request->get('articlePasswordNew', ''));

        if ('' === $plain || !empty($edit->password)) {
            return;
        }

        $cid = (int) $edit->cid;

        if ($cid <= 0) {
            return;
        }

        $maxViews = max(0, (int) $edit->request->get('articlePasswordMaxViews', 0));
        $validDays = max(0, (int) $edit->request->get('articlePasswordValidDays', 0));

        try {
            self::createPassword(_t('文章 #%d', $cid), $plain, $maxViews, $validDays, [$cid]);
        } catch (\Throwable $e) {
            error_log('ArticlePassword: ' . $e->getMessage());
        }
    }

    public static function deleteContent($post, $edit)
    {
        $cid = 0;

        if (is_array($post)) {
            $cid = (int) ($post['cid'] ?? 0);
        } elseif (is_object($post)) {
            $cid = (int) ($post->cid ?? 0);
        }

        if ($cid > 0) {
            self::deleteLinksForCid($cid);
        }
    }

    // ---------------------------------------------------------------------
    // 管理操作
    // ---------------------------------------------------------------------

    public static function createPassword(string $name, string $plain, int $maxViews, int $validDays, array $cids): int
    {
        $db = Db::get();
        $now = time();
        $expiresAt = $validDays > 0 ? $now + $validDays * 86400 : 0;

        $id = (int) $db->query($db->insert('table.article_passwords')->rows([
            'name' => $name,
            'passwordHash' => password_hash($plain, PASSWORD_DEFAULT),
            'maxViews' => max(0, $maxViews),
            'views' => 0,
            'expiresAt' => $expiresAt,
            'status' => 'active',
            'created' => $now,
            'updated' => $now,
        ]), Db::WRITE);

        if ($id <= 0) {
            throw new \RuntimeException(_t('创建访问密码失败'));
        }

        self::link($id, $cids);
        self::resetCache();

        return $id;
    }

    public static function resetPassword(int $id, string $plain, int $maxViews, int $validDays)
    {
        $db = Db::get();
        $now = time();
        $expiresAt = $validDays > 0 ? $now + $validDays * 86400 : 0;

        $db->query($db->update('table.article_passwords')->rows([
            'passwordHash' => password_hash($plain, PASSWORD_DEFAULT),
            'maxViews' => max(0, $maxViews),
            'views' => 0,
            'expiresAt' => $expiresAt,
            'status' => 'active',
            'updated' => $now,
        ])->where('id = ?', $id), Db::WRITE);

        self::resetCache();
    }

    public static function updateLimits(int $id, int $maxViews, int $validDays)
    {
        $db = Db::get();
        $now = time();
        $expiresAt = $validDays > 0 ? $now + $validDays * 86400 : 0;

        $db->query($db->update('table.article_passwords')->rows([
            'maxViews' => max(0, $maxViews),
            'expiresAt' => $expiresAt,
            'updated' => $now,
        ])->where('id = ?', $id), Db::WRITE);

        self::resetCache();
    }

    public static function revokePassword(int $id)
    {
        $db = Db::get();
        $db->query($db->update('table.article_passwords')->rows([
            'status' => 'revoked',
            'updated' => time(),
        ])->where('id = ?', $id), Db::WRITE);

        self::resetCache();
    }

    public static function deletePassword(int $id)
    {
        $db = Db::get();
        $db->query($db->delete('table.article_password_links')->where('passwordId = ?', $id), Db::WRITE);
        $db->query($db->delete('table.article_passwords')->where('id = ?', $id), Db::WRITE);

        self::resetCache();
    }

    public static function link(int $passwordId, array $cids)
    {
        $db = Db::get();
        $cids = array_values(array_unique(array_filter(array_map('intval', $cids), function ($cid) {
            return $cid > 0;
        })));

        foreach ($cids as $cid) {
            $content = $db->fetchRow($db->select('cid')->from('table.contents')
                ->where('cid = ? AND (type = ? OR type = ?)', $cid, 'post', 'page')->limit(1));

            if (!$content) {
                continue;
            }

            $exists = $db->fetchRow($db->select('cid')->from('table.article_password_links')
                ->where('passwordId = ? AND cid = ?', $passwordId, $cid)->limit(1));

            if (!$exists) {
                $db->query($db->insert('table.article_password_links')->rows([
                    'passwordId' => $passwordId,
                    'cid' => $cid,
                    'created' => time(),
                ]), Db::WRITE);
            }
        }

        self::resetCache();
    }

    public static function unlink(int $passwordId, int $cid)
    {
        $db = Db::get();
        $db->query($db->delete('table.article_password_links')
            ->where('passwordId = ? AND cid = ?', $passwordId, $cid), Db::WRITE);

        self::resetCache();
    }

    public static function deleteLinksForCid(int $cid)
    {
        $db = Db::get();
        $db->query($db->delete('table.article_password_links')->where('cid = ?', $cid), Db::WRITE);

        self::resetCache();
    }

    /**
     * @return array{expired:int, attempts:int, orphans:int}
     */
    public static function cleanup(): array
    {
        $db = Db::get();
        $now = time();

        $expired = (int) $db->query($db->update('table.article_passwords')->rows([
            'status' => 'revoked',
            'updated' => $now,
        ])->where('status = ? AND expiresAt > 0 AND expiresAt <= ?', 'active', $now), Db::WRITE);

        $attempts = (int) $db->query($db->delete('table.article_password_attempts')
            ->where('lockedUntil < ? AND updated < ?', $now, $now - 86400), Db::WRITE);

        $orphans = 0;

        $links = $db->fetchAll($db->select('passwordId', 'cid')->from('table.article_password_links'));
        foreach ($links as $link) {
            $cid = (int) $link['cid'];
            $exists = $db->fetchRow($db->select('cid')->from('table.contents')
                ->where('cid = ?', $cid)->limit(1));

            if (!$exists) {
                $db->query($db->delete('table.article_password_links')
                    ->where('passwordId = ? AND cid = ?', (int) $link['passwordId'], $cid), Db::WRITE);
            }
        }

        $rows = $db->fetchAll($db->select('id')->from('table.article_passwords'));
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $link = $db->fetchRow($db->select('cid')->from('table.article_password_links')
                ->where('passwordId = ?', $id)->limit(1));

            if (!$link) {
                $db->query($db->delete('table.article_passwords')->where('id = ?', $id), Db::WRITE);
                $orphans++;
            }
        }

        self::resetCache();

        return ['expired' => $expired, 'attempts' => $attempts, 'orphans' => $orphans];
    }

    /**
     * @return array<int, array>
     */
    public static function listPasswords(): array
    {
        $db = Db::get();
        $passwords = $db->fetchAll($db->select()->from('table.article_passwords')
            ->order('created', Db::SORT_DESC));
        $links = $db->fetchAll($db->select('passwordId', 'cid')->from('table.article_password_links'));

        $counts = [];
        foreach ($links as $link) {
            $id = (int) $link['passwordId'];
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }

        foreach ($passwords as &$password) {
            $password['articleCount'] = $counts[(int) $password['id']] ?? 0;
        }
        unset($password);

        return $passwords;
    }

    /**
     * @return array<int, array>
     */
    public static function listArticles(): array
    {
        $db = Db::get();
        $links = $db->fetchAll($db->select('passwordId', 'cid')->from('table.article_password_links'));

        $grouped = [];
        foreach ($links as $link) {
            $cid = (int) $link['cid'];
            $grouped[$cid][] = (int) $link['passwordId'];
        }

        if (empty($grouped)) {
            return [];
        }

        $cids = array_keys($grouped);
        $placeholders = implode(',', array_map('intval', $cids));
        $contents = $db->fetchAll($db->select('cid', 'title', 'type', 'status')
            ->from('table.contents')->where('cid IN (' . $placeholders . ')'));

        $byCid = [];
        foreach ($contents as $content) {
            $byCid[(int) $content['cid']] = $content;
        }

        $result = [];
        foreach ($grouped as $cid => $passwordIds) {
            if (!isset($byCid[$cid])) {
                continue;
            }

            $content = $byCid[$cid];
            $content['passwordCount'] = count($passwordIds);
            $result[] = $content;
        }

        usort($result, function ($a, $b) {
            return $b['passwordCount'] <=> $a['passwordCount'];
        });

        return $result;
    }

    public static function safeReturn(string $url, string $siteUrl): string
    {
        $url = trim($url);

        if ('' === $url || 0 === strpos($url, '//')) {
            return $siteUrl;
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (empty($host)) {
            return 0 === strpos($url, '/') ? $url : $siteUrl;
        }

        $siteHost = parse_url($siteUrl, PHP_URL_HOST);

        return ($siteHost && 0 === strcasecmp($host, $siteHost)) ? $url : $siteUrl;
    }
}
