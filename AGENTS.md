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
完整套件（unit + security + db），任选其一：

本机有 PHP 8.2+（启用 pdo_sqlite、sqlite3、curl）时：
```
tools/phpunit.sh --testsuite unit,security,db
```

无本地 PHP 时用仓库内置 Docker 配置：
```
docker compose --profile test run --rm test
```
- 首次运行由 `tools/phpunit.sh` 下载并校验 PHPUnit 9.6 phar，需要外网。
- 只想跑单个套件：`docker compose --profile test run --rm test sh tools/phpunit.sh --testsuite unit`。
- 测试镜像使用 `php:8.2-fpm`（内置 pdo_sqlite/sqlite3/curl），不依赖 MySQL 服务。

## 5. 跑一次 Docker 验证能正常运行
仓库根目录已提供 `Dockerfile` + `docker-compose.yml`（nginx + PHP 8.2-FPM + SQLite3）：
```
docker compose up -d --build
curl -fsS -o /dev/null -w "%{http_code}\n" http://localhost:8080/install.php
docker compose down
```
期望返回 `200` 且 install 页面能正常渲染；失败则先修再进入提交。
- 安装时数据库适配器选「Pdo 驱动 SQLite 适配器」，数据库文件填 `usr/typecho.db`；
  不需要数据库主机/用户/密码。
- 常用覆盖变量：`TYPECHO_PORT`（默认 8080）、`TYPECHO_PHP_IMAGE`、
  `TYPECHO_NGINX_IMAGE`（默认 `nginx:alpine`，可换国内镜像）。
- 镜像默认值：PHP `docker.m.daocloud.io/library/php:8.2-fpm`；
  nginx 可用 `docker.m.daocloud.io/library/nginx:alpine` 覆盖。
- Api 插件可通过 `Authorization` 或 `X-Typecho-Token` 认证，nginx 已透传这两个头。

## 6. 按功能提交到 git
- 一个功能 / 一个 bug = 一个 commit；对应测试和实现放在同一个 commit。
- 不把无关改动混进同一个 commit，不提交未通过第 4、5 步的代码。
- 提交信息：
  - 新功能：`feat(<scope>): <描述>`
  - 修 bug：`fix(<scope>): <描述>`
  - 测试补充：`test(<scope>): <描述>`

## 当前机器环境限制（2026-12）
- 本机 PATH 中没有 PHP，单测与运行优先使用仓库 Docker 配置。
- Docker 镜像源可拉取（已验证 `php:8.2-fpm`）；首次 `docker compose build` 仍需要能访问镜像源，
  可用 `TYPECHO_PHP_IMAGE` / `TYPECHO_NGINX_IMAGE` 覆盖为国内镜像。
- 若镜像拉取失败，可安装 PHP 8.2+（启用 pdo_sqlite、sqlite3、curl）后本地跑单测。
