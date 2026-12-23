# Typecho PHP-FPM 镜像（Web 服务由 nginx 提供，数据库使用 SQLite3）
#
# 基础镜像可通过构建参数切换（默认使用国内镜像源）：
#   docker build --build-arg PHP_IMAGE=docker.1ms.run/library/php:8.2-fpm .
#
# 官方 php:8.2-fpm 已内置 pdo_sqlite / sqlite3 / curl / mbstring，
# 这里只追加 Typecho 需要的 PHP 配置，不安装 MySQL 扩展。
ARG PHP_IMAGE=docker.m.daocloud.io/library/php:8.2-fpm
FROM ${PHP_IMAGE}

ARG TZ=Asia/Shanghai

RUN { \
      echo 'upload_max_filesize = 32M'; \
      echo 'post_max_size = 32M'; \
      echo 'memory_limit = 256M'; \
      echo 'date.timezone = '"${TZ}"; \
    } > /usr/local/etc/php/conf.d/typecho.ini

WORKDIR /var/www/html

# PHP-FPM 监听 9000，由 docker-compose 中的 nginx 转发
EXPOSE 9000
CMD ["php-fpm", "-F"]
