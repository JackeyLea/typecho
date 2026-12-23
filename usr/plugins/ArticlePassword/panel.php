<?php

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

use Typecho\Date;
use Typecho\Db;
use TypechoPlugin\ArticlePassword\Plugin;

/** 访问密码管理面板（admin/extending.php 加载，运行于后台框架内） */

$panelUrl = $options->adminUrl . 'extending.php?panel=' . urlencode('ArticlePassword/panel.php');
$selfUrl = (string) $request->getRequestUrl();

if (!$user->pass('administrator', true)) {
    throw new \Typecho\Widget\Exception(_t('没有权限'), 403);
}

$tab = (string) $request->get('tab', 'passwords');
$tab = in_array($tab, ['passwords', 'articles'], true) ? $tab : 'passwords';

/** 处理所有写操作：在输出任何内容之前完成，便于重定向 */
if ($request->isPost()) {
    $security->protect();

    $do = (string) $request->get('do');

    try {
        switch ($do) {
            case 'create':
                $name = trim((string) $request->get('name', ''));
                $plain = trim((string) $request->get('password', ''));
                $generated = false;

                if ('' === $plain) {
                    $plain = bin2hex(random_bytes(8));
                    $generated = true;
                }

                $maxViews = max(0, (int) $request->get('maxViews', 0));
                $validDays = max(0, (int) $request->get('validDays', 0));
                $cids = array_values(array_filter(array_map('intval', (array) $request->getArray('cids'))));

                if (empty($cids)) {
                    throw new \Typecho\Widget\Exception(_t('请至少选择一篇文章'));
                }

                $id = Plugin::createPassword(
                    '' !== $name ? $name : _t('密码 #%d', time()),
                    $plain,
                    $maxViews,
                    $validDays,
                    $cids
                );

                $message = _t('访问密码已创建（ID %d）', $id);
                if ($generated) {
                    $message .= ' ' . _t('生成密码：%s（仅显示一次）', $plain);
                }
                \Widget\Notice::alloc()->set($message, 'success');
                break;

            case 'update':
                $id = (int) $request->get('id', 0);
                $plain = trim((string) $request->get('password', ''));
                $maxViews = max(0, (int) $request->get('maxViews', 0));
                $validDays = max(0, (int) $request->get('validDays', 0));

                if ($id <= 0) {
                    throw new \Typecho\Widget\Exception(_t('无效的密码 ID'));
                }

                if ('' !== $plain) {
                    Plugin::resetPassword($id, $plain, $maxViews, $validDays);
                    \Widget\Notice::alloc()->set(_t('密码已重置，查看次数已归零'), 'success');
                } else {
                    Plugin::updateLimits($id, $maxViews, $validDays);
                    \Widget\Notice::alloc()->set(_t('次数/到期时间已更新'), 'success');
                }
                break;

            case 'revoke':
                Plugin::revokePassword((int) $request->get('id', 0));
                \Widget\Notice::alloc()->set(_t('密码已注销，关联文章仍保持锁定'), 'success');
                break;

            case 'delete':
                Plugin::deletePassword((int) $request->get('id', 0));
                \Widget\Notice::alloc()->set(_t('密码已删除；没有其他密码的文章将变回公开'), 'success');
                break;

            case 'link':
                $id = (int) $request->get('id', 0);
                $cids = array_map('intval', (array) $request->getArray('cids'));

                if ($id > 0) {
                    Plugin::link($id, $cids);
                    \Widget\Notice::alloc()->set(_t('文章关联已更新'), 'success');
                }
                break;

            case 'unlink':
                Plugin::unlink((int) $request->get('id', 0), (int) $request->get('cid', 0));
                \Widget\Notice::alloc()->set(_t('关联已解除'), 'success');
                break;

            case 'cleanup':
                $result = Plugin::cleanup();
                \Widget\Notice::alloc()->set(
                    _t('清理完成：过期密码 %d，锁定记录 %d，无关联密码 %d', $result['expired'],
                        $result['attempts'], $result['orphans']),
                    'success'
                );
                break;
        }
    } catch (\Throwable $e) {
        \Widget\Notice::alloc()->set($e->getMessage(), 'error');
    }

    $response->redirect($panelUrl . '&tab=' . urlencode($tab));
    return;
}

$now = time();
$passwords = Plugin::listPasswords();
$articles = Plugin::listArticles();
$editId = (int) $request->get('edit', 0);
$editPassword = $editId > 0 ? Plugin::passwordById($editId) : null;
$editRemainingDays = 0;
if ($editPassword && (int) $editPassword['expiresAt'] > 0) {
    $editRemainingDays = max(0, (int) ceil(((int) $editPassword['expiresAt'] - time()) / 86400));
}
$detailCid = (int) $request->get('cid', 0);
$detailLinks = $detailCid > 0 ? Plugin::linkedPasswords($detailCid) : [];

$statusLabel = function (array $password) use ($now): string {
    switch (Plugin::stateOf($password, $now)) {
        case 'expired':
            return _t('已过期');
        case 'exhausted':
            return _t('次数用尽');
        case 'revoked':
            return _t('已注销');
        default:
            return _t('有效');
    }
};

$formatTime = function (int $timestamp): string {
    return $timestamp > 0 ? (new Date($timestamp))->format('Y-m-d H:i') : _t('永久');
};

$db = Db::get();
$keyword = trim((string) $request->get('q', ''));
$candidateSelect = $db->select('cid', 'title', 'type', 'created')->from('table.contents')
    ->where('(type = ? OR type = ?)', 'post', 'page')
    ->order('created', Db::SORT_DESC)
    ->limit(50);

if ('' !== $keyword) {
    $candidateSelect->where('title LIKE ?', '%' . $keyword . '%');
}

$candidates = $db->fetchAll($candidateSelect);

$csrf = $security->getToken($selfUrl);

include 'header.php';
include 'menu.php';
?>
<main class="main">
    <div class="body container">
        <?php include 'page-title.php'; ?>

        <div class="row typecho-page-main" role="main">
            <div class="col-mb-12">
                <ul class="typecho-option-tabs">
                    <li class="<?php echo 'passwords' === $tab ? 'current' : ''; ?>">
                        <a href="<?php echo $panelUrl; ?>&tab=passwords"><?php _e('按密码'); ?></a>
                    </li>
                    <li class="<?php echo 'articles' === $tab ? 'current' : ''; ?>">
                        <a href="<?php echo $panelUrl; ?>&tab=articles"><?php _e('按文章'); ?></a>
                    </li>
                </ul>

                <?php if ('passwords' === $tab): ?>
                    <form method="get" action="<?php echo htmlspecialchars($options->adminUrl . 'extending.php', ENT_QUOTES, 'UTF-8'); ?>"
                          class="typecho-list-operate">
                        <input type="hidden" name="panel" value="ArticlePassword/panel.php" />
                        <input type="hidden" name="tab" value="passwords" />
                        <input type="text" name="q" class="text-s"
                               value="<?php echo htmlspecialchars($keyword, ENT_QUOTES, 'UTF-8'); ?>"
                               placeholder="<?php _e('按标题搜索文章'); ?>" />
                        <button type="submit" class="btn btn-s"><?php _e('搜索'); ?></button>
                    </form>

                    <section class="typecho-list">
                        <h3><?php _e('创建访问密码'); ?></h3>
                        <form method="post" action="<?php echo htmlspecialchars($selfUrl, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="_" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>" />
                            <input type="hidden" name="do" value="create" />
                            <input type="hidden" name="tab" value="passwords" />

                            <ul class="typecho-option">
                                <li>
                                    <label class="typecho-label" for="ap-name"><?php _e('标签'); ?></label>
                                    <input type="text" id="ap-name" name="name" class="text w-60"
                                           placeholder="<?php _e('例如：会员资料 / 客户 A'); ?>" />
                                </li>
                                <li>
                                    <label class="typecho-label" for="ap-password"><?php _e('密码'); ?></label>
                                    <input type="text" id="ap-password" name="password" class="text w-60"
                                           autocomplete="off" placeholder="<?php _e('留空自动生成'); ?>" />
                                </li>
                                <li>
                                    <label class="typecho-label"><?php _e('限制'); ?></label>
                                    <?php _e('查看次数'); ?>
                                    <input type="number" name="maxViews" value="0" min="0" class="text-s" />
                                    <?php _e('（0 表示不限）'); ?>
                                    &nbsp;
                                    <?php _e('有效天数'); ?>
                                    <input type="number" name="validDays" value="0" min="0" class="text-s" />
                                    <?php _e('（0 表示永久）'); ?>
                                </li>
                                <li>
                                    <label class="typecho-label"><?php _e('选择文章（最近 50 篇）'); ?></label>
                                    <div style="max-height:220px;overflow:auto;margin-top:8px">
                                        <?php if (empty($candidates)): ?>
                                            <p class="description"><?php _e('没有可关联的文章'); ?></p>
                                        <?php else: ?>
                                            <?php foreach ($candidates as $candidate): ?>
                                                <label style="display:block">
                                                    <input type="checkbox" name="cids[]"
                                                           value="<?php echo (int) $candidate['cid']; ?>" />
                                                    <?php echo htmlspecialchars($candidate['title']); ?>
                                                    <small>#<?php echo (int) $candidate['cid']; ?>
                                                        (<?php echo htmlspecialchars($candidate['type']); ?>)</small>
                                                </label>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </div>
                                </li>
                                <li>
                                    <button type="submit" class="btn primary"><?php _e('创建并关联'); ?></button>
                                </li>
                            </ul>
                        </form>
                    </section>

                    <section class="typecho-list">
                        <h3><?php _e('密码列表'); ?></h3>
                        <?php if (empty($passwords)): ?>
                            <p class="description"><?php _e('还没有访问密码。'); ?></p>
                        <?php else: ?>
                            <table class="typecho-list-table">
                                <thead>
                                <tr>
                                    <th><?php _e('ID'); ?></th>
                                    <th><?php _e('标签'); ?></th>
                                    <th><?php _e('关联文章'); ?></th>
                                    <th><?php _e('已用 / 上限'); ?></th>
                                    <th><?php _e('到期'); ?></th>
                                    <th><?php _e('状态'); ?></th>
                                    <th><?php _e('操作'); ?></th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($passwords as $password): ?>
                                    <?php $id = (int) $password['id']; ?>
                                    <tr>
                                        <td><?php echo $id; ?></td>
                                        <td><?php echo htmlspecialchars((string) $password['name']); ?></td>
                                        <td><a href="<?php echo $panelUrl; ?>&tab=articles">
                                            <?php echo (int) $password['articleCount']; ?></a></td>
                                        <td><?php echo (int) $password['views']; ?> /
                                            <?php echo (int) $password['maxViews'] > 0
                                                ? (int) $password['maxViews'] : _t('不限'); ?></td>
                                        <td><?php echo $formatTime((int) $password['expiresAt']); ?></td>
                                        <td><?php echo $statusLabel($password); ?></td>
                                        <td>
                                            <a href="<?php echo $panelUrl; ?>&tab=passwords&edit=<?php echo $id; ?>">
                                                <?php _e('编辑'); ?></a>
                                            <form method="post"
                                                  action="<?php echo htmlspecialchars($selfUrl, ENT_QUOTES, 'UTF-8'); ?>"
                                                  style="display:inline">
                                                <input type="hidden" name="_"
                                                       value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>" />
                                                <input type="hidden" name="do" value="revoke" />
                                                <input type="hidden" name="tab" value="passwords" />
                                                <input type="hidden" name="id" value="<?php echo $id; ?>" />
                                                <button type="submit" class="btn btn-s"
                                                        onclick="return confirm('<?php _e('确认注销该密码？关联文章仍保持锁定。'); ?>')">
                                                    <?php _e('注销'); ?></button>
                                            </form>
                                            <form method="post"
                                                  action="<?php echo htmlspecialchars($selfUrl, ENT_QUOTES, 'UTF-8'); ?>"
                                                  style="display:inline">
                                                <input type="hidden" name="_"
                                                       value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>" />
                                                <input type="hidden" name="do" value="delete" />
                                                <input type="hidden" name="tab" value="passwords" />
                                                <input type="hidden" name="id" value="<?php echo $id; ?>" />
                                                <button type="submit" class="btn btn-s btn-warn"
                                                        onclick="return confirm('<?php _e('确认删除？没有其他密码的文章会变回公开。'); ?>')">
                                                    <?php _e('删除'); ?></button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>

                        <form method="post" action="<?php echo htmlspecialchars($selfUrl, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="_" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>" />
                            <input type="hidden" name="do" value="cleanup" />
                            <input type="hidden" name="tab" value="passwords" />
                            <button type="submit" class="btn btn-s"><?php _e('清理过期密码 / 锁定记录 / 无关联密码'); ?></button>
                        </form>
                    </section>

                    <?php if ($editPassword): ?>
                        <section class="typecho-list">
                            <h3><?php _e('编辑密码 #%d', (int) $editPassword['id']); ?></h3>
                            <form method="post" action="<?php echo htmlspecialchars($selfUrl, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="_"
                                       value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>" />
                                <input type="hidden" name="do" value="update" />
                                <input type="hidden" name="tab" value="passwords" />
                                <input type="hidden" name="id" value="<?php echo (int) $editPassword['id']; ?>" />
                                <ul class="typecho-option">
                                    <li>
                                        <label class="typecho-label" for="ap-new-password"><?php _e('新密码'); ?></label>
                                        <input type="text" id="ap-new-password" name="password" class="text w-60"
                                               autocomplete="off"
                                               placeholder="<?php _e('留空只更新次数/到期，不重置密码'); ?>" />
                                    </li>
                                    <li>
                                        <label class="typecho-label"><?php _e('限制'); ?></label>
                                        <?php _e('查看次数'); ?>
                                        <input type="number" name="maxViews" min="0" class="text-s"
                                               value="<?php echo (int) $editPassword['maxViews']; ?>" />
                                        &nbsp;
                                        <?php _e('有效天数'); ?>
                                        <input type="number" name="validDays" min="0" class="text-s"
                                               value="<?php echo $editRemainingDays; ?>" />
                                        <span class="description"><?php _e('填写新密码时查看次数会归零；生效后按天数重新计算到期。'); ?></span>
                                    </li>
                                    <li>
                                        <button type="submit" class="btn primary"><?php _e('保存'); ?></button>
                                        <a href="<?php echo $panelUrl; ?>&tab=passwords"><?php _e('取消'); ?></a>
                                    </li>
                                </ul>
                            </form>
                        </section>
                    <?php endif; ?>
                <?php else: ?>
                    <section class="typecho-list">
                        <h3><?php _e('按文章查看'); ?></h3>
                        <?php if (empty($articles)): ?>
                            <p class="description"><?php _e('还没有文章关联访问密码。'); ?></p>
                        <?php else: ?>
                            <table class="typecho-list-table">
                                <thead>
                                <tr>
                                    <th><?php _e('CID'); ?></th>
                                    <th><?php _e('标题'); ?></th>
                                    <th><?php _e('类型'); ?></th>
                                    <th><?php _e('密码数'); ?></th>
                                    <th><?php _e('操作'); ?></th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($articles as $article): ?>
                                    <tr>
                                        <td><?php echo (int) $article['cid']; ?></td>
                                        <td><?php echo htmlspecialchars((string) $article['title']); ?></td>
                                        <td><?php echo htmlspecialchars((string) $article['type']); ?></td>
                                        <td><?php echo (int) $article['passwordCount']; ?></td>
                                        <td>
                                            <a href="<?php echo $panelUrl; ?>&tab=articles&cid=<?php echo (int) $article['cid']; ?>">
                                                <?php _e('管理关联'); ?></a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </section>

                    <?php if ($detailCid > 0): ?>
                        <section class="typecho-list">
                            <h3><?php _e('文章 #%d 的访问密码', $detailCid); ?></h3>
                            <?php if (empty($detailLinks)): ?>
                                <p class="description"><?php _e('该文章没有关联密码。'); ?></p>
                            <?php else: ?>
                                <table class="typecho-list-table">
                                    <thead>
                                    <tr>
                                        <th><?php _e('ID'); ?></th>
                                        <th><?php _e('标签'); ?></th>
                                        <th><?php _e('状态'); ?></th>
                                        <th><?php _e('操作'); ?></th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($detailLinks as $link): ?>
                                        <tr>
                                            <td><?php echo (int) $link['id']; ?></td>
                                            <td><?php echo htmlspecialchars((string) $link['name']); ?></td>
                                            <td><?php echo $statusLabel($link); ?></td>
                                            <td>
                                                <form method="post"
                                                      action="<?php echo htmlspecialchars($selfUrl, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="_"
                                                           value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>" />
                                                    <input type="hidden" name="do" value="unlink" />
                                                    <input type="hidden" name="tab" value="articles" />
                                                    <input type="hidden" name="cid" value="<?php echo $detailCid; ?>" />
                                                    <input type="hidden" name="id"
                                                           value="<?php echo (int) $link['id']; ?>" />
                                                    <button type="submit" class="btn btn-s btn-warn"
                                                            onclick="return confirm('<?php _e('确认解除该密码与本文的关联？'); ?>')">
                                                        <?php _e('解绑'); ?></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php endif; ?>

                            <form method="post" action="<?php echo htmlspecialchars($selfUrl, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="_"
                                       value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>" />
                                <input type="hidden" name="do" value="link" />
                                <input type="hidden" name="tab" value="articles" />
                                <input type="hidden" name="cids[]" value="<?php echo $detailCid; ?>" />
                                <ul class="typecho-option">
                                    <li>
                                        <label class="typecho-label" for="ap-link-id"><?php _e('关联已有密码'); ?></label>
                                        <select id="ap-link-id" name="id">
                                            <?php foreach ($passwords as $password): ?>
                                                <option value="<?php echo (int) $password['id']; ?>">
                                                    #<?php echo (int) $password['id']; ?>
                                                    <?php echo htmlspecialchars((string) $password['name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-s"><?php _e('关联'); ?></button>
                                    </li>
                                </ul>
                            </form>
                        </section>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php
include 'copyright.php';
include 'footer.php';
