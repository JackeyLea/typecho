# 本地执行流程

## 目的

在本地验证改动是否影响功能与测试用例，并把改动整理成**上游易合并的原子提交**，同时把
测试环境、测试流程文档等纯本地产物完全排除在仓库之外。

## 1. 测试环境

没有本地 PHP 时使用 Docker。仓库自带包装脚本（本地专用，不入库）：

```bash
# 构建镜像（首次或 --rebuild）并跑 unit,security,db 三套件
tools/docker-test.sh                  # 默认 PHP 8.2

# 版本矩阵（CI 覆盖 7.4–8.6，本地至少验证 8.2 + 7.4）
tools/docker-test.sh --php 7.4

# 覆盖率（PCOV 已内置进镜像）
tools/docker-test.sh --coverage

# 单个测试 / 透传参数
tools/docker-test.sh --filter HttpClientTest
tools/docker-test.sh --testsuite security

# 旧版 SQLite 适配器开关（env 透传）
TYPECHO_TEST_SQLITE_ADAPTER=SQLite tools/docker-test.sh --testsuite db

# 网络受限时用国内镜像源（仅构建期）
PHP_IMAGE=docker.m.daocloud.io/library/php tools/docker-test.sh --rebuild
PHPUNIT_URL=https://<镜像>/phpunit-9.6.38.phar tools/docker-test.sh --rebuild
```

镜像产物 `typecho-phpunit:php<ver>` 缓存在本地；仓库不拷贝进镜像，改代码无需重建。

### Docker Compose（推荐入口，本地专用）

`docker-compose.yml` 在仓库根目录（已 git 排除），一站式管理预览与测试：

```bash
docker compose up -d web                              # 预览站点 → http://localhost:8080
docker compose run --rm test --testsuite unit,security,db   # SQLite 测试套件
docker compose --profile db up -d mysql pgsql         # 起数据库容器（数据存命名卷）
docker compose --profile db run --rm test-db --testsuite db  # 跑 MySQL/PG 适配器测试
docker compose stop web && docker compose start web   # 停/启预览
docker compose down                                   # 全部停止（数据库数据保留）

# 重置预览安装（删配置与库，从 0 重新走安装向导）
docker compose stop web
docker compose run --rm --entrypoint sh web -c \
  'rm -f /app/config.inc.php /app/usr/*.db && rm -rf /app/usr/uploads && mkdir /app/usr/uploads'
docker compose start web
```

- `web` 以 root 运行：安装器/上传目录的属主不会再出现 uid 冲突
- 重装站点后恢复 Api 插件（二选一）：后台插件页启用，或
  `docker compose exec -w /app web php -r 'require "config.inc.php"; require "usr/plugins/Api/Plugin.php"; \TypechoPlugin\Api\Plugin::activate();'`
- `test` / `test-db` 的镜像由 `tools/docker/phpunit/Dockerfile` 自动构建（首次 run 时）

## 2. 改动验证流程

1. 改代码/测试。
2. `tools/docker-test.sh`（8.2）跑全套件，期望全绿。
3. `tools/docker-test.sh --php 7.4` 确认兼容。
4. （可选）`tools/docker-test.sh --coverage` 看目标类覆盖率变化。
5. （可选，涉及多个提交的）验证可二分性：检出中间提交再跑一次，应为绿：
   ```bash
   git checkout <中间提交> && tools/docker-test.sh && git checkout -
   ```

## 3. 提交约定

- **一个提交只包含一个功能/一个 bug 的改动**，方便上游挑选合并。
- **修复优先**：依赖该修复的测试必须放在修复之后的提交里，保证每个提交单独都是绿的。
- 测试、fixture 按功能拆分（如 happy path / rebinding 各为一个提交）。
- 提交信息：祈使句、标题简洁，正文说明原因与场景（参考上游风格）。
- 提交前 `git status` 确认没有把本地环境文件带进去。

## 4. Pull Request 流程

### 时机：一个 PR 一个主题，不是一次修复一个 PR

同一主题下的**多个修复/测试/小重构可以放在同一个分支、同一个 PR**，不需要每个修复都开 PR。
建议在以下条件**全部满足**时开 PR（也可提前开 Draft 征求意见）：

1. 该主题的工作已完成，不再追加提交；
2. 本地 lint + PHPUnit 矩阵全绿（至少 7.4 / 8.2，最好跑满 7.4–8.5）；
3. 分支基于最新 `origin/master`，且已推送到自己的 fork；
4. 工作区干净，没有本地产物被带进提交；
5. 分支寿命建议不超过 1–2 周；若超过约 10 个提交或 500 行改动，考虑拆成多个主题。

### 步骤

```bash
# 1) 同步基线（有更新时 rebase，避免合并冲突）
git fetch origin master && git rebase origin/master

# 2) 就绪检查 + 自动生成标题/正文/compare 链接（可选跑测试）
tools/pr-prepare.sh --with-tests

# 3) 浏览器打开脚本输出的 compare 链接：
#    base = typecho/typecho:master, head = 你的 fork 分支
# 4) 按上游模板填写：Fixes #<issue> + ## Proposed Changes
#    （没有关联 issue 时删除 Fixes 行）
# 5) 等待 CI（lint 7.4/8.5、PHPUnit 7.4–8.5），合并后切回 master
```

说明：

- PR 不是把提交推到上游，而是请求把 **你 fork 的分支**合并进 `typecho/typecho:master`。
- 分支名以 `fix/` 开头时，上游 workflow 会在合并后自动同步到 `dev`；其他分支需维护者打 label。
- 开 PR 前顺手在 GitHub 网页确认目标文件没有被上游改动（避免重复修复/冲突）。

### 提醒机制

到达上述「可以开 PR」的状态时，助手会**主动提醒**，并同时给出建议的 **PR 标题和正文**
（当前主题 + 三个提交的摘要）。任何时候也可以运行 `tools/pr-prepare.sh` 自行复查。

## 5. 上游未合并时：本地集成与分支基线

上游迟迟未合并 PR 时，把已完成的主题分支合进**本地 master** 即可，不影响 PR：

```bash
git fetch origin master
git checkout master
git merge --ff-only origin/master          # 先对齐上游
# 多个独立主题一次性合并（改动文件互不重叠时可用 octopus）
git merge tests/http-client tests/router tests/plugin tests/db \
          tests/cookie-response tests/validate \
          -m "Merge all local test branches (pending upstream PRs)"
```

- 只移动**本地 `master`**；`tests/*` 分支与 `origin/*` 远端引用不变，PR 不受任何影响。
- 本地 master 会比 `origin/master` 多一个合并提交：**不要推到 fork 的 master**（除非明确要同步）。
- 上游合并后同步：`git fetch origin && git merge --ff-only origin/master`。

### 新工作从哪条基线拉分支（关键）

| 场景 | 基线 | 说明 |
|---|---|---|
| 全新的 bug 修复 / 新主题 | `origin/master` | ✅ 新 PR 只含本次改动 |
| 给已有 PR 追加修改 | 对应的 `tests/<topic>` 分支 | 只更新那个 PR |
| 本地日常开发与验证 | 本地已合并的 `master` | 享受全部测试，但**不要**据此开 PR |

```bash
# ✅ 正确
git fetch origin master && git checkout -b fix/some-bug origin/master

# ❌ 错误：会带上所有未合并的测试提交，新 PR 变臃肿
git checkout -b fix/some-bug master
```

## 6. 绝不提交清单

以下文件仅本地存在，已在 `.git/info/exclude` 中排除：

- `tools/docker/`（Dockerfile）
- `tools/docker-test.sh`（包装脚本）
- `tools/pr-prepare.sh`（PR 就绪检查/文案生成）
- 本文件
- `tools/bin/phpunit.phar`（`tools/phpunit.sh` 的产物）

**不要**用 `.gitignore` 记录它们，也不要为它们写文档到 README/CONTRIBUTING。
