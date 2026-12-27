<?php

namespace TypechoPlugin\TwoFactor;

use Typecho\Common;
use Typecho\Cookie;
use Typecho\Db;
use Typecho\Plugin as TypechoPlugin;
use Typecho\Plugin\PluginInterface;
use Typecho\Request;
use Typecho\Response as HttpResponse;
use Typecho\Widget\Helper\Form;
use Typecho\Widget\Helper\Form\Element\Number;
use Typecho\Widget\Response as WidgetResponse;
use Utils\Helper;
use Widget\Notice;
use Widget\Options;
use Widget\User;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 两步验证（TOTP）：纯插件实现，核心只提供登录二次验证与登录页输出两个钩子。
 * 仅 Web 后台密码登录强制验证；API Token（simpleLogin）与 XML-RPC（temporary）保持豁免。
 * 数据保存在插件自建表 twofactor 中，不改安装 SQL 与用户表。
 *
 * @package TwoFactor
 * @author JackeyLea
 * @version 1.0.0
 * @link https://typecho.org
 */
class Plugin implements PluginInterface
{
    public const CHALLENGE_COOKIE = '__typecho_2fa';
    public const SKEW = 1;
    public const CHALLENGE_TTL = 300;
    public const MAX_ATTEMPTS = 5;
    public const RECOVERY_COUNT = 8;

    public static function activate()
    {
        self::createTable();
        Helper::addAction('twofactor', '\TypechoPlugin\TwoFactor\Action');
        Helper::addPanel(3, 'TwoFactor/panel.php', _t('两步验证'), _t('管理账号的两步验证'), 'subscriber');

        TypechoPlugin::factory(User::class)->loginVerify = __CLASS__ . '::loginVerify';
        TypechoPlugin::factory('admin/login.php')->form = __CLASS__ . '::loginForm';
    }

    public static function deactivate()
    {
        Helper::removeAction('twofactor');
        Helper::removePanel(3, 'TwoFactor/panel.php');
    }

    public static function config(Form $form)
    {
        $skew = new Number('skew', null, self::SKEW, _t('时间容差（个 30 秒窗口）'));
        $skew->setDescription(_t('允许前后多少个 30 秒窗口，0-2，默认 1；服务器时钟偏差较大时再调大'));
        $form->addInput($skew);

        $ttl = new Number('challengeTtl', null, self::CHALLENGE_TTL, _t('二次验证有效期（秒）'));
        $ttl->setDescription(_t('密码通过后等待输入验证码的时间，60-900，默认 300'));
        $form->addInput($ttl);

        $max = new Number('maxAttempts', null, self::MAX_ATTEMPTS, _t('验证码最大尝试次数'));
        $max->setDescription(_t('超过后需要重新输入账号密码，3-10，默认 5'));
        $form->addInput($max);
    }

    public static function personalConfig(Form $form)
    {
    }

    /**
     * @return array{skew:int, challengeTtl:int, maxAttempts:int}
     */
    public static function settings(Options $options): array
    {
        try {
            $config = $options->plugin('TwoFactor');
        } catch (\Typecho\Plugin\Exception $e) {
            $config = null;
        }

        return [
            'skew' => min(2, max(0, (int) ($config->skew ?? self::SKEW))),
            'challengeTtl' => min(900, max(60, (int) ($config->challengeTtl ?? self::CHALLENGE_TTL))),
            'maxAttempts' => min(10, max(3, (int) ($config->maxAttempts ?? self::MAX_ATTEMPTS))),
        ];
    }

    public static function createTable()
    {
        $db = Db::get();
        $prefix = $db->getPrefix();
        $table = $prefix . 'twofactor';

        switch ($db->getAdapter()->getDriver()) {
            case 'mysql':
                $ddl = 'CREATE TABLE IF NOT EXISTS `' . $table . '` (
  `uid` INT NOT NULL,
  `secret` VARCHAR(64) DEFAULT NULL,
  `enabled` INT NOT NULL DEFAULT 0,
  `recovery` TEXT DEFAULT NULL,
  `lastStep` BIGINT NOT NULL DEFAULT 0,
  `challengeHash` VARCHAR(64) DEFAULT NULL,
  `challengeExpires` INT NOT NULL DEFAULT 0,
  `challengeAttempts` INT NOT NULL DEFAULT 0,
  `challengeExpire` INT NOT NULL DEFAULT 0,
  `challengeReferer` TEXT DEFAULT NULL,
  `updated` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`uid`)
) DEFAULT CHARSET = utf8mb4';
                break;
            case 'pgsql':
                $ddl = 'CREATE TABLE IF NOT EXISTS "' . $table . '" (
  "uid" INT NOT NULL PRIMARY KEY,
  "secret" VARCHAR(64) DEFAULT NULL,
  "enabled" INT NOT NULL DEFAULT 0,
  "recovery" TEXT DEFAULT NULL,
  "lastStep" BIGINT NOT NULL DEFAULT 0,
  "challengeHash" VARCHAR(64) DEFAULT NULL,
  "challengeExpires" INT NOT NULL DEFAULT 0,
  "challengeAttempts" INT NOT NULL DEFAULT 0,
  "challengeExpire" INT NOT NULL DEFAULT 0,
  "challengeReferer" TEXT DEFAULT NULL,
  "updated" INT NOT NULL DEFAULT 0
)';
                break;
            default:
                $ddl = 'CREATE TABLE IF NOT EXISTS "' . $table . '" (
  "uid" INTEGER NOT NULL PRIMARY KEY,
  "secret" VARCHAR(64) DEFAULT NULL,
  "enabled" INTEGER NOT NULL DEFAULT 0,
  "recovery" TEXT DEFAULT NULL,
  "lastStep" INTEGER NOT NULL DEFAULT 0,
  "challengeHash" VARCHAR(64) DEFAULT NULL,
  "challengeExpires" INTEGER NOT NULL DEFAULT 0,
  "challengeAttempts" INTEGER NOT NULL DEFAULT 0,
  "challengeExpire" INTEGER NOT NULL DEFAULT 0,
  "challengeReferer" TEXT DEFAULT NULL,
  "updated" INTEGER NOT NULL DEFAULT 0
)';
        }

        $db->query($ddl, Db::WRITE);
    }

    public static function rowFor(int $uid): ?array
    {
        $db = Db::get();
        $row = $db->fetchRow($db->select()->from('table.twofactor')->where('uid = ?', $uid)->limit(1));
        return empty($row) ? null : $row;
    }

    public static function isEnabled(int $uid): bool
    {
        $row = self::rowFor($uid);
        return !empty($row) && 1 === (int) $row['enabled'] && !empty($row['secret']);
    }

    public static function beginEnrollment(int $uid): string
    {
        $secret = Totp::generateSecret();
        $db = Db::get();
        $rows = [
            'secret' => $secret,
            'enabled' => 0,
            'recovery' => null,
            'lastStep' => 0,
            'challengeHash' => null,
            'challengeExpires' => 0,
            'challengeAttempts' => 0,
            'challengeExpire' => 0,
            'challengeReferer' => null,
            'updated' => time(),
        ];

        if (null === self::rowFor($uid)) {
            $rows['uid'] = $uid;
            $db->query($db->insert('table.twofactor')->rows($rows));
        } else {
            $db->query($db->update('table.twofactor')->rows($rows)->where('uid = ?', $uid));
        }

        return $secret;
    }

    /**
     * 校验并确认绑定的验证码；成功后返回一次性明文恢复码，失败返回 null。
     *
     * @return string[]|null
     */
    public static function confirmEnrollment(int $uid, string $code, int $now, int $skew = self::SKEW): ?array
    {
        $row = self::rowFor($uid);
        if (empty($row) || 1 === (int) $row['enabled'] || empty($row['secret'])) {
            return null;
        }

        $step = 0;
        if (!Totp::verify((string) $row['secret'], $code, $now, $skew, Totp::PERIOD, 0, $step)) {
            return null;
        }

        $codes = Totp::generateRecoveryCodes(self::RECOVERY_COUNT);
        $hashes = array_map([Totp::class, 'hashRecoveryCode'], $codes);
        $db = Db::get();
        $db->query($db->update('table.twofactor')->rows([
            'enabled' => 1,
            'recovery' => json_encode(array_values($hashes)),
            'lastStep' => $step,
            'updated' => $now,
        ])->where('uid = ?', $uid));

        return $codes;
    }

    public static function disable(int $uid)
    {
        $db = Db::get();
        $db->query($db->delete('table.twofactor')->where('uid = ?', $uid));
    }

    /**
     * @return string[]|null
     */
    public static function regenerateRecovery(int $uid): ?array
    {
        if (!self::isEnabled($uid)) {
            return null;
        }

        $codes = Totp::generateRecoveryCodes(self::RECOVERY_COUNT);
        $hashes = array_map([Totp::class, 'hashRecoveryCode'], $codes);
        $db = Db::get();
        $db->query($db->update('table.twofactor')->rows([
            'recovery' => json_encode(array_values($hashes)),
            'updated' => time(),
        ])->where('uid = ?', $uid));

        return $codes;
    }

    public static function verifySecondFactor(int $uid, string $code, int $now, int $skew = self::SKEW): bool
    {
        $row = self::rowFor($uid);
        if (empty($row) || 1 !== (int) $row['enabled'] || empty($row['secret'])) {
            return false;
        }

        $step = 0;
        if (Totp::verify((string) $row['secret'], $code, $now, $skew, Totp::PERIOD, (int) $row['lastStep'], $step)) {
            $db = Db::get();
            $db->query($db->update('table.twofactor')->rows([
                'lastStep' => $step,
                'updated' => $now,
            ])->where('uid = ?', $uid));
            return true;
        }

        $decoded = json_decode((string) ($row['recovery'] ?? ''), true);
        $hashes = is_array($decoded) ? $decoded : [];
        $matched = null;
        if (Totp::verifyRecoveryCode($hashes, $code, $matched)) {
            $remaining = array_values(array_filter($hashes, function ($hash) use ($matched) {
                return $hash !== $matched;
            }));
            $db = Db::get();
            $db->query($db->update('table.twofactor')->rows([
                'recovery' => json_encode($remaining),
                'updated' => $now,
            ])->where('uid = ?', $uid));
            return true;
        }

        return false;
    }

    /**
     * 为已启用 2FA 的用户创建登录 challenge，返回明文 token（Cookie 值）。
     */
    public static function startChallenge(
        int $uid,
        int $expire = 0,
        string $referer = '',
        int $ttl = self::CHALLENGE_TTL,
        ?int $now = null
    ): string {
        $now = $now ?? time();
        $token = bin2hex(random_bytes(16));
        $hash = hash('sha256', $token);
        $db = Db::get();
        $db->query($db->update('table.twofactor')->rows([
            'challengeHash' => $hash,
            'challengeExpires' => $now + $ttl,
            'challengeAttempts' => 0,
            'challengeExpire' => $expire,
            'challengeReferer' => $referer,
            'updated' => $now,
        ])->where('uid = ?', $uid));

        return $token;
    }

    public static function findChallenge(string $token, int $now, ?int &$uid = null): ?array
    {
        $token = trim($token);
        if ('' === $token) {
            return null;
        }

        $db = Db::get();
        $row = $db->fetchRow($db->select()->from('table.twofactor')
            ->where('challengeHash = ?', hash('sha256', $token))
            ->limit(1));

        if (empty($row) || (int) $row['challengeExpires'] <= $now) {
            return null;
        }

        $uid = (int) $row['uid'];
        return $row;
    }

    public static function clearChallenge(int $uid, ?int $now = null)
    {
        $db = Db::get();
        $db->query($db->update('table.twofactor')->rows([
            'challengeHash' => null,
            'challengeExpires' => 0,
            'challengeAttempts' => 0,
            'challengeExpire' => 0,
            'challengeReferer' => null,
            'updated' => $now ?? time(),
        ])->where('uid = ?', $uid));
    }

    /**
     * @return array{attempts:int, exhausted:bool}
     */
    public static function bumpChallengeAttempts(int $uid, int $maxAttempts, ?int $now = null): array
    {
        $now = $now ?? time();
        $row = self::rowFor($uid);
        $attempts = (int) ($row['challengeAttempts'] ?? 0) + 1;

        if ($attempts >= $maxAttempts) {
            self::clearChallenge($uid, $now);
            return ['attempts' => $attempts, 'exhausted' => true];
        }

        $db = Db::get();
        $db->query($db->update('table.twofactor')->rows([
            'challengeAttempts' => $attempts,
            'updated' => $now,
        ])->where('uid = ?', $uid));

        return ['attempts' => $attempts, 'exhausted' => false];
    }

    public static function panelCsrf(int $uid, string $secret): string
    {
        return hash_hmac('sha256', 'twofactor-panel|' . $uid, $secret);
    }

    public static function loginCsrf(int $uid, string $challengeHash, string $secret): string
    {
        return hash_hmac('sha256', 'twofactor-login|' . $uid . '|' . $challengeHash, $secret);
    }

    /**
     * 核心钩子：密码校验通过后触发。返回 null 走原流程；需要 2FA 时写 challenge 并跳转。
     *
     * @param mixed $userWidget
     * @param array $user
     * @return bool|null
     */
    public static function loginVerify($userWidget, $user, string $name, string $password, bool $temporarily, int $expire)
    {
        if ($temporarily) {
            return null;
        }

        $uid = (int) ($user['uid'] ?? 0);
        if ($uid <= 0 || !self::isEnabled($uid)) {
            return null;
        }

        $options = Options::alloc();
        $settings = self::settings($options);
        $request = Request::getInstance();
        $referer = (string) $request->get('referer', '');
        $token = self::startChallenge($uid, $expire, $referer, $settings['challengeTtl']);

        Cookie::set(self::CHALLENGE_COOKIE, $token, $settings['challengeTtl']);
        Notice::alloc()->set(_t('请输入两步验证码'), 'notice');

        self::redirect((string) $options->loginUrl . '?twoFactor=1');
        return null;
    }

    /**
     * 登录页钩子：仅当存在有效 challenge 且 URL 为 twoFactor=1 时输出验证码表单。
     *
     * @param mixed $request
     */
    public static function loginForm($request)
    {
        if ('1' !== (string) $request->get('twoFactor', '')) {
            return;
        }

        $token = Cookie::get(self::CHALLENGE_COOKIE);
        if (null === $token || '' === $token) {
            return;
        }

        $row = self::findChallenge((string) $token, time());
        if (null === $row) {
            return;
        }

        $options = Options::alloc();
        $csrf = self::loginCsrf((int) $row['uid'], (string) $row['challengeHash'], (string) $options->secret);
        $action = Common::url('/action/twofactor', (string) $options->index);
        $loginUrl = (string) $options->loginUrl;
        $escAction = htmlspecialchars($action, ENT_QUOTES, 'UTF-8');
        $escCsrf = htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8');
        $escLogin = htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8');

        echo '<div class="typecho-twofactor" id="typecho-twofactor">'
            . '<p><strong>' . _t('两步验证') . '</strong></p>'
            . '<form action="' . $escAction . '" method="post">'
            . '<input type="hidden" name="do" value="verify" />'
            . '<input type="hidden" name="_twofactor" value="' . $escCsrf . '" />'
            . '<p><label for="twofactor-code" class="sr-only">' . _t('验证码或恢复码') . '</label>'
            . '<input type="text" id="twofactor-code" name="code" class="text-l w-100" '
            . 'placeholder="' . _t('6 位验证码或恢复码') . '" autocomplete="one-time-code" autofocus required /></p>'
            . '<p class="submit"><button type="submit" class="btn btn-l w-100 primary">' . _t('验证') . '</button></p>'
            . '</form>'
            . '<p class="more-link"><a href="' . $escLogin . '">' . _t('返回账号登录') . '</a></p>'
            . '</div>'
            . '<script>(function(){var f=document.querySelector(\'.typecho-login form[name="login"]\');if(f){f.style.display=\'none\';}'
            . 'var i=document.getElementById(\'twofactor-code\');if(i){i.focus();}})();</script>';
    }

    public static function redirect(string $url): void
    {
        $response = new WidgetResponse(Request::getInstance(), HttpResponse::getInstance());
        $response->redirect($url);
    }
}
