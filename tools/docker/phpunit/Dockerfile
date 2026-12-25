# Test-only image for tools/docker-test.sh: official PHP CLI + pinned PHPUnit phar.
# The repository is NOT copied in; it is mounted at /app when the container runs,
# so the same image works for every checkout and every branch.
#
#   docker build --build-arg PHP_VERSION=8.2 -t typecho-phpunit:php8.2 .
#   docker run --rm -v "$PWD":/app -w /app typecho-phpunit:php8.2
#
# ENABLE_PCOV=0 skips the coverage driver (needed when PCOV does not compile
# against a very new PHP version, e.g. 8.5+).
#
# Mirrors for restricted networks (both optional):
#   --build-arg PHP_IMAGE=docker.m.daocloud.io/library/php
#   --build-arg PHPUNIT_URL=https://<mirror>/phpunit-9.6.38.phar

ARG PHP_IMAGE=php
ARG PHP_VERSION=8.2

FROM ${PHP_IMAGE}:${PHP_VERSION}-cli AS ext-builder

ARG ENABLE_PCOV=1

# PCOV is a PECL extension, so it is compiled in a builder stage and only the
# resulting .so is carried into the final image. The official images ship the
# $PHPIZE_DEPS toolchain, so no apt-get is needed (their old-releases repos 404).
RUN set -eux; \
    mkdir -p /opt/pcov; \
    if [ "$ENABLE_PCOV" = "1" ]; then \
        pecl install pcov; \
        cp "$(php -r 'echo ini_get("extension_dir");')/pcov.so" /opt/pcov/pcov.so; \
        echo 'extension=pcov.so' > /opt/pcov/pcov.ini; \
    fi

FROM ${PHP_IMAGE}:${PHP_VERSION}-cli

# 1 installs the MySQL/PostgreSQL drivers so the server-backed Db tests can run.
# Needs apt for libpq; the official images still have working repos for supported
# versions (7.4's old bullseye-security repo 404s, so keep this off there).
ARG ENABLE_DB_DRIVERS=0

ARG PHPUNIT_VERSION=9.6.38
ARG PHPUNIT_SHA256=6b5235f282c6ccab3674ac27c5b1ddbd1da838e74bf07002ddcfd030d31298d7
ARG PHPUNIT_URL=

COPY --from=ext-builder /opt/pcov /opt/pcov

RUN set -eux; \
    if [ -f /opt/pcov/pcov.so ]; then \
        cp /opt/pcov/pcov.so "$(php -r 'echo ini_get("extension_dir");')/pcov.so"; \
        cp /opt/pcov/pcov.ini /usr/local/etc/php/conf.d/pcov.ini; \
    fi; \
    rm -rf /opt/pcov

RUN set -eux; \
    if [ "$ENABLE_DB_DRIVERS" = "1" ]; then \
        apt-get update; \
        apt-get install -y --no-install-recommends libpq-dev; \
        rm -rf /var/lib/apt/lists/*; \
        docker-php-ext-install -j"$(nproc)" pdo_mysql mysqli pdo_pgsql pgsql; \
    fi

# Same pinned phar and checksum as tools/phpunit.sh, downloaded with PHP itself
# so the image needs no curl/wget binary.
RUN set -eux; \
    mkdir -p /opt/phpunit; \
    php -r "copy(getenv('PHPUNIT_URL') ?: 'https://phar.phpunit.de/phpunit-${PHPUNIT_VERSION}.phar', '/opt/phpunit/phpunit.phar');"; \
    echo "${PHPUNIT_SHA256}  /opt/phpunit/phpunit.phar" | sha256sum -c -

WORKDIR /app

ENTRYPOINT ["php", "/opt/phpunit/phpunit.phar"]
CMD ["--testsuite", "unit,security,db"]
