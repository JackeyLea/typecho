<?php

namespace TypechoPlugin\ArticlePassword;

use Typecho\Cookie;
use Widget\ActionInterface;
use Widget\Base;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 处理前台访问密码提交。
 *
 * @package ArticlePassword
 */
class Action extends Base implements ActionInterface
{
    public function action()
    {
        if (!$this->request->isPost()) {
            $this->response->redirect($this->options->siteUrl);
            return;
        }

        $cid = (int) $this->request->get('cid', 0);
        $plain = (string) $this->request->get('articlePassword', '');
        $token = (string) $this->request->get('_ap', '');
        $return = Plugin::safeReturn((string) $this->request->get('return', ''), (string) $this->options->siteUrl);

        if ($cid <= 0 || !hash_equals(Plugin::csrfToken($cid, (string) $this->options->secret), $token)) {
            $this->response->redirect($return);
            return;
        }

        $content = $this->db->fetchRow($this->db->select('cid', 'type', 'password')
            ->from('table.contents')->where('cid = ?', $cid)->limit(1));

        if (!$content || !in_array($content['type'], ['post', 'page'], true)) {
            $this->response->redirect($return);
            return;
        }

        // 核心密码由原框架处理，插件不接管
        if (!empty($content['password'])) {
            $this->response->redirect($return);
            return;
        }

        $options = $this->options;
        $settings = Plugin::settings($options);
        $ipHash = Plugin::ipHash($this->request->getIp(), (string) $options->secret);
        $now = time();

        if (Plugin::isLockedOut($cid, $ipHash, $now)) {
            $this->response->redirect(self::withQuery($return, 'ap_locked=1'));
            return;
        }

        $matched = null;
        foreach (Plugin::passwordsForCid($cid) as $password) {
            if (Plugin::isUsable($password, $now) && Plugin::verifyPassword($password, $plain)) {
                $matched = $password;
                break;
            }
        }

        if (null !== $matched) {
            $updated = Plugin::consumePassword((int) $matched['id'], $now);

            if (null === $updated) {
                $this->response->redirect(self::withQuery($return, 'ap_error=1'));
                return;
            }

            $seconds = (int) $settings['sessionHours'] * 3600;
            $expires = $now + $seconds;
            $session = Plugin::sessionToken(
                $cid,
                (int) $matched['id'],
                $expires,
                (string) $options->secret
            );

            Cookie::set(Plugin::cookieName($cid), $session, $seconds);
            Plugin::clearAttempts($cid, $ipHash);

            $this->response->redirect($return);
            return;
        }

        Plugin::recordFailure($cid, $ipHash, $settings, $now);
        $this->response->redirect(self::withQuery($return, 'ap_error=1'));
    }

    private static function withQuery(string $url, string $query): string
    {
        $separator = false === strpos($url, '?') ? '?' : '&';
        return $url . $separator . $query;
    }
}
