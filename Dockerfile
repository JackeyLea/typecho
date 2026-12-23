# Typecho 运行/测试镜像
#
# 基础镜像与 Debian 源均可通过构建参数切换（默认使用国内镜像源）：
#   docker build --build-arg PHP_IMAGE=docker.1ms.run/library/php:8.2-apache .
#   docker compose build --build-arg DEBIAN_MIRROR=mirrors.tuna.tsinghua.edu.cn
ARG PHP_IMAGE=docker.m.daocloud.io/library/php:8.2-apache
FROM ${PHP_IMAGE}

ARG DEBIAN_MIRROR=mirrors.aliyun.com
ARG TZ=Asia/Shanghai

# 替换 Debian 官方源为国内镜像（兼容 deb822 的 debian.sources 与旧版 sources.list）
RUN set -eux; \
    if [ -f /etc/apt/sources.list.d/debian.sources ]; then \
      sed -i "s|deb.debian.org|${DEBIAN_MIRROR}|g; s|security.debian.org|${DEBIAN_MIRROR}|g" \
        /etc/apt/sources.list.d/debian.sources; \
    fi; \
    if [ -f /etc/apt/sources.list ]; then \
      sed -i "s|deb.debian.org|${DEBIAN_MIRROR}|g; s|security.debian.org|${DEBIAN_MIRROR}|g" \
        /etc/apt/sources.list; \
    fi; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
      libpng-dev libjpeg62-turbo-dev libfreetype6-dev libzip-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql mysqli gd zip; \
    apt-get purge -y --auto-remove; \
    rm -rf /var/lib/apt/lists/*

# Typecho 所需扩展：mbstring/json/Reflection 官方镜像已内置，
# 数据库驱动 pdo_sqlite/sqlite3 亦已内置，这里补齐 pdo_mysql/mysqli/gd/zip。
RUN a2enmod rewrite \
 && { \
      echo 'upload_max_filesize = 32M'; \
      echo 'post_max_size = 32M'; \
      echo 'memory_limit = 256M'; \
      echo 'date.timezone = '"${TZ}"; \
    } > /usr/local/etc/php/conf.d/typecho.ini

WORKDIR /var/www/html

# 便于容器内直接执行 bundle；源码通过 volume 挂载，构建阶段不复制仓库内容。
EXPOSE 80
