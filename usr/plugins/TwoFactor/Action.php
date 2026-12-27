<?php

namespace TypechoPlugin\TwoFactor;

use Typecho\Common;
use Typecho\Cookie;
use Typecho\Plugin as TypechoPlugin;
use Widget\ActionInterface;
use Widget\Base;
use Widget\Notice;
use Widget\User;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 两步验证动作入口：登录第二步校验与后台自助管理（绑定/解绑/恢复码）。
 *
 * @package TwoFactor
 */
class Action extends Base implements ActionInterface
{
    public function action()
    {
        $do = (string) $this->request->get('do', 'verify');

        if (!$this->request->isPost()) {
            $this->response->redirect((string) $this->options->loginUrl);
            return;
        }

        if ('verify' === $do) {
            $this->verifyLogin();
            return;
        }

        $this->panelAction($do);
    }

    private function verifyLogin()
    {
        $token = (string) Cookie::get(Plugin::CHALLENGE_COOKIE, '');
        $now = time();

        if ('' === $token) {
            Notice::alloc()->set(_t('登录验证已失效，请重新登录'), 'error');
            $this->response->redirect((string) $this->options->loginUrl);
            return;
        }

        $row = Plugin::findChallenge($token, $now);
        if (null === $row) {
            Cookie::delete(Plugin::CHALLENGE_COOKIE);
            Notice::alloc()->set(_t('登录验证已失效，请重新登录'), 'error');
            $this->response->redirect((string) $this->options->loginUrl);
            return;
        }

        $uid = (int) $row['uid'];
        $expectedCsrf = Plugin::loginCsrf($uid, (string) $row['challengeHash'], (string) $this->options->secret);
        $providedCsrf = (string) $this->request->get('_twofactor', '');

        if (!hash_equals($expectedCsrf, $providedCsrf)) {
            Notice::alloc()->set(_t('请求校验失败，请重试'), 'error');
            $this->response->redirect((string) $this->options->loginUrl . '?twoFactor=1');
            return;
        }

        $settings = Plugin::settings($this->options);
        $code = trim((string) $this->request->get('code', ''));

        if ('' !== $code && Plugin::verifySecondFactor($uid, $code, $now, $settings['skew'])) {
            $userRow = $this->db->fetchRow($this->db->select()->from('table.users')->where('uid = ?', $uid)->limit(1));
            $expire = (int) $row['challengeExpire'];
            $referer = (string) ($row['challengeReferer'] ?? '');

            Plugin::clearChallenge($uid, $now);
            Cookie::delete(Plugin::CHALLENGE_COOKIE);

            if (empty($userRow)) {
                Notice::alloc()->set(_t('用户不存在'), 'error');
                $this->response->redirect((string) $this->options->loginUrl);
                return;
            }

            $userWidget = User::alloc();
            if (!$userWidget->simpleLogin($userRow, false, $expire)) {
                Notice::alloc()->set(_t('登录失败，请重新登录'), 'error');
                $this->response->redirect((string) $this->options->loginUrl);
                return;
            }

            TypechoPlugin::factory('Widget\Login')->call(
                'loginSuccess',
                $userWidget,
                (string) $userRow['name'],
                '',
                $expire > 0
            );

            $adminUrl = (string) $this->options->adminUrl;
            $siteUrl = (string) $this->options->siteUrl;

            if (
                '' !== $referer
                && (0 === strpos($referer, $adminUrl) || 0 === strpos($referer, $siteUrl))
            ) {
                $target = $referer;
            } elseif (!$userWidget->pass('contributor', true)) {
                $target = (string) $this->options->profileUrl;
            } else {
                $target = $adminUrl;
            }

            $this->response->redirect($target);
            return;
        }

        sleep(1);
        $result = Plugin::bumpChallengeAttempts($uid, $settings['maxAttempts'], $now);

        if ($result['exhausted']) {
            Cookie::delete(Plugin::CHALLENGE_COOKIE);
            Notice::alloc()->set(_t('验证码错误次数过多，请重新输入账号密码'), 'error');
            $this->response->redirect((string) $this->options->loginUrl);
            return;
        }

        Notice::alloc()->set(_t('验证码或恢复码错误'), 'error');
        $this->response->redirect((string) $this->options->loginUrl . '?twoFactor=1');
    }

    private function panelAction(string $do)
    {
        if (!$this->user->hasLogin()) {
            $this->response->redirect((string) $this->options->loginUrl);
            return;
        }

        $uid = (int) $this->user->uid;
        $providedCsrf = (string) $this->request->get('_twofactor', '');
        $expectedCsrf = Plugin::panelCsrf($uid, (string) $this->options->secret);

        if (!hash_equals($expectedCsrf, $providedCsrf)) {
            Notice::alloc()->set(_t('请求校验失败'), 'error');
            $this->redirectPanel();
            return;
        }

        $settings = Plugin::settings($this->options);
        $password = (string) $this->request->get('password', '');
        $code = trim((string) $this->request->get('code', ''));

        switch ($do) {
            case 'begin':
                if (!$this->passwordValid($uid, $password)) {
                    Notice::alloc()->set(_t('当前密码错误'), 'error');
                    $this->redirectPanel();
                    return;
                }

                Plugin::beginEnrollment($uid);
                Notice::alloc()->set(_t('请使用验证器录入密钥并输入验证码完成绑定'), 'notice');
                break;

            case 'confirm':
                $codes = Plugin::confirmEnrollment($uid, $code, time(), $settings['skew']);
                if (null === $codes) {
                    Notice::alloc()->set(_t('验证码错误'), 'error');
                    break;
                }

                Notice::alloc()->set(
                    _t('两步验证已启用，恢复码（仅显示一次，请立即保存）：%s', implode(' ', $codes)),
                    'success'
                );
                break;

            case 'disable':
                if (!$this->passwordValid($uid, $password)) {
                    Notice::alloc()->set(_t('当前密码错误'), 'error');
                    break;
                }

                if (!Plugin::verifySecondFactor($uid, $code, time(), $settings['skew'])) {
                    Notice::alloc()->set(_t('验证码或恢复码错误'), 'error');
                    break;
                }

                Plugin::disable($uid);
                Cookie::delete(Plugin::CHALLENGE_COOKIE);
                Notice::alloc()->set(_t('两步验证已关闭'), 'success');
                break;

            case 'regen':
                if (!$this->passwordValid($uid, $password)) {
                    Notice::alloc()->set(_t('当前密码错误'), 'error');
                    break;
                }

                $codes = Plugin::regenerateRecovery($uid);
                if (null === $codes) {
                    Notice::alloc()->set(_t('两步验证未启用'), 'error');
                    break;
                }

                Notice::alloc()->set(
                    _t('新的恢复码（仅显示一次，请立即保存）：%s', implode(' ', $codes)),
                    'success'
                );
                break;

            default:
                break;
        }

        $this->redirectPanel();
    }

    private function passwordValid(int $uid, string $password): bool
    {
        if ('' === $password) {
            return false;
        }

        $row = $this->db->fetchRow($this->db->select('password')->from('table.users')->where('uid = ?', $uid)->limit(1));
        return !empty($row) && Common::hashValidate($password, (string) $row['password']);
    }

    private function redirectPanel()
    {
        $url = (string) $this->options->adminUrl . 'extending.php?panel=' . urlencode('TwoFactor/panel.php');
        $this->response->redirect($url);
    }
}
