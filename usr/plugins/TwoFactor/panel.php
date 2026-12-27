<?php

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

use Typecho\Common;
use TypechoPlugin\TwoFactor\Plugin;
use TypechoPlugin\TwoFactor\Totp;

/** 两步验证自助管理面板（admin/extending.php 加载） */

$user->pass('subscriber');

$uid = (int) $user->uid;
$row = Plugin::rowFor($uid);
$enabled = Plugin::isEnabled($uid);
$pendingSecret = (!$enabled && !empty($row['secret'])) ? (string) $row['secret'] : '';
$recoveryLeft = 0;

if ($enabled) {
    $decoded = json_decode((string) ($row['recovery'] ?? ''), true);
    $recoveryLeft = is_array($decoded) ? count($decoded) : 0;
}

$actionUrl = Common::url('/action/twofactor', (string) $options->index);
$csrf = Plugin::panelCsrf($uid, (string) $options->secret);
$escAction = htmlspecialchars($actionUrl, ENT_QUOTES, 'UTF-8');
$escCsrf = htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8');

include 'header.php';
include 'menu.php';
?>
<main class="main">
    <div class="body container">
        <?php include 'page-title.php'; ?>

        <div class="row typecho-page-main" role="main">
            <div class="col-mb-12 col-tb-8">
                <section id="twofactor-status">
                    <h3><?php _e('两步验证（TOTP）'); ?></h3>
                    <?php if ($enabled): ?>
                        <p><?php _e('当前状态：已启用。'); ?>
                            <?php _e('剩余可用恢复码：%d 个。', $recoveryLeft); ?></p>
                    <?php elseif ('' !== $pendingSecret): ?>
                        <p><?php _e('当前状态：待确认绑定。请用验证器应用（Google Authenticator、Microsoft Authenticator 等）录入下面的密钥，或打开链接，然后输入 6 位验证码完成绑定。'); ?></p>
                        <ul class="typecho-option">
                            <li>
                                <label class="typecho-label"><?php _e('密钥'); ?></label>
                                <code id="twofactor-secret"><?php echo htmlspecialchars($pendingSecret, ENT_QUOTES, 'UTF-8'); ?></code>
                            </li>
                            <li>
                                <label class="typecho-label"><?php _e('验证器链接'); ?></label>
                                <a href="<?php echo htmlspecialchars(Totp::buildUri($pendingSecret, (string) $user->name), ENT_QUOTES, 'UTF-8'); ?>">
                                    <?php _e('在验证器中打开'); ?>
                                </a>
                            </li>
                        </ul>
                    <?php else: ?>
                        <p><?php _e('当前状态：未启用。启用后，Web 后台登录在输入密码后还需要输入验证器中的 6 位验证码（XML-RPC 与 API 令牌不受影响）。'); ?></p>
                    <?php endif; ?>
                </section>

                <?php if (!$enabled && '' === $pendingSecret): ?>
                    <section id="twofactor-begin">
                        <h3><?php _e('启用两步验证'); ?></h3>
                        <form method="post" action="<?php echo $escAction; ?>">
                            <input type="hidden" name="do" value="begin" />
                            <input type="hidden" name="_twofactor" value="<?php echo $escCsrf; ?>" />
                            <ul class="typecho-option">
                                <li>
                                    <label class="typecho-label" for="twofactor-begin-password"><?php _e('当前密码'); ?></label>
                                    <input type="password" id="twofactor-begin-password" name="password" class="text w-60"
                                           autocomplete="current-password" required />
                                </li>
                            </ul>
                            <button type="submit" class="btn primary"><?php _e('生成密钥'); ?></button>
                        </form>
                    </section>
                <?php elseif (!$enabled): ?>
                    <section id="twofactor-confirm">
                        <h3><?php _e('确认绑定'); ?></h3>
                        <form method="post" action="<?php echo $escAction; ?>">
                            <input type="hidden" name="do" value="confirm" />
                            <input type="hidden" name="_twofactor" value="<?php echo $escCsrf; ?>" />
                            <ul class="typecho-option">
                                <li>
                                    <label class="typecho-label" for="twofactor-confirm-code"><?php _e('6 位验证码'); ?></label>
                                    <input type="text" id="twofactor-confirm-code" name="code" class="text-s"
                                           inputmode="numeric" autocomplete="one-time-code" required />
                                </li>
                            </ul>
                            <button type="submit" class="btn primary"><?php _e('确认启用'); ?></button>
                        </form>
                    </section>
                <?php else: ?>
                    <section id="twofactor-disable">
                        <h3><?php _e('关闭两步验证'); ?></h3>
                        <form method="post" action="<?php echo $escAction; ?>">
                            <input type="hidden" name="do" value="disable" />
                            <input type="hidden" name="_twofactor" value="<?php echo $escCsrf; ?>" />
                            <ul class="typecho-option">
                                <li>
                                    <label class="typecho-label" for="twofactor-disable-password"><?php _e('当前密码'); ?></label>
                                    <input type="password" id="twofactor-disable-password" name="password" class="text w-60"
                                           autocomplete="current-password" required />
                                </li>
                                <li>
                                    <label class="typecho-label" for="twofactor-disable-code"><?php _e('验证码或恢复码'); ?></label>
                                    <input type="text" id="twofactor-disable-code" name="code" class="text w-60"
                                           autocomplete="one-time-code" required />
                                </li>
                            </ul>
                            <button type="submit" class="btn"><?php _e('关闭两步验证'); ?></button>
                        </form>
                    </section>

                    <section id="twofactor-regen">
                        <h3><?php _e('重新生成恢复码'); ?></h3>
                        <p><?php _e('旧恢复码会立即失效，新恢复码仅显示一次。'); ?></p>
                        <form method="post" action="<?php echo $escAction; ?>">
                            <input type="hidden" name="do" value="regen" />
                            <input type="hidden" name="_twofactor" value="<?php echo $escCsrf; ?>" />
                            <ul class="typecho-option">
                                <li>
                                    <label class="typecho-label" for="twofactor-regen-password"><?php _e('当前密码'); ?></label>
                                    <input type="password" id="twofactor-regen-password" name="password" class="text w-60"
                                           autocomplete="current-password" required />
                                </li>
                            </ul>
                            <button type="submit" class="btn"><?php _e('生成新恢复码'); ?></button>
                        </form>
                    </section>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php
include 'copyright.php';
include 'common-js.php';
include 'footer.php';
