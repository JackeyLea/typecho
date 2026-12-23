# 开发流程（改 bug / 加功能都必须执行）

每次动代码前按下面的顺序做，不允许跳步。

## 1. 先分析影响范围（不写代码）
- 用 grep/read 找出被改动函数、类、接口的**所有**调用点与实现，覆盖：
  - `var/`（核心库、Widget）、`usr/`（插件、主题）、`admin/`、`install.php`、`index.php`
  - 插件 hook / 过滤器、i18n 文案（`_t()` 参数）、模板、数据库表结构
- 输出一份影响清单：`模块 -> 文件 -> 需要同步改的点`。
- 确认清单里**每一个**点在本次都更新到（签名、返回值、错误处理、文案、调用方）。
- 有跨模块影响时必须同步改完，不能只改一处留下不一致。

## 2. 修改
- 只改影响清单内的文件；遵循现有风格，不引入未使用的依赖。

## 3. 补单元测试
- 测试目录：`tests/Unit`、`tests/Security`、`tests/Db`。
- 纯逻辑用 PHPUnit TestCase；数据库用 `tests/Db/SqliteTestCase.php` 派生；
  真实 MySQL/PostgreSQL 用 `tests/Db/ServerDbTestCase.php`（无环境变量时自动 skip）。
- 一个修复/功能至少覆盖：正常路径 + 本次修的边界/回归点。

## 4. 跑一次单元测试
完整套件（unit + security + db）：
```
tools/phpunit.sh --testsuite unit,security,db
```
在 Windows 无本地 PHP 时用 Docker：
```
docker run --rm -v "${PWD}:/app" -w /app php:8.2-cli \
  sh tools/phpunit.sh --testsuite unit,security,db
```
（`tools/phpunit.sh` 会自动下载并校验 PHPUnit 9.6 phar。）

## 5. 跑一次 Docker 验证能正常运行
```
docker run --rm -d --name typecho-check -v "${PWD}:/app" -p 8080:8080 \
  php:8.2-cli php -S 0.0.0.0:8080 -t /app
curl -fsS -o /dev/null -w "%{http_code}\n" http://localhost:8080/install.php
docker rm -f typecho-check
```
期望返回 `200` 且 install 页面能正常渲染；失败则先修再进入提交。

## 6. 按功能提交到 git
- 一个功能 / 一个 bug = 一个 commit；对应测试和实现放在同一个 commit。
- 不把无关改动混进同一个 commit，不提交未通过第 4、5 步的代码。
- 提交信息：
  - 新功能：`feat(<scope>): <描述>`
  - 修 bug：`fix(<scope>): <描述>`
  - 测试补充：`test(<scope>): <描述>`

## 当前机器环境限制（2026-12）
- 本机未安装 PHP（PATH 与常见目录均无 `php.exe`）。
- Docker 可用，但容器内无法访问外网，`php:8.2-cli` 镜像未拉取、`docker pull` 超时。
- 因此第 4、5 步当前**无法执行**；需先二选一：
  1. 安装 PHP 8.2+（启用 pdo_sqlite、sqlite3、curl），或
  2. 给 Docker 配置可用的镜像加速/代理并 `docker pull php:8.2-cli`。
- 环境恢复前，涉及代码的改动必须先说明“未跑单测/Docker”的原因，不得假装已通过。
