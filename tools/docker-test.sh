#!/usr/bin/env bash
# Run the PHPUnit suites in a Docker image, so no local PHP is needed.
#
#   tools/docker-test.sh                    # PHP 8.2, all suites
#   tools/docker-test.sh --php 7.4          # another official php:<ver>-cli image
#   tools/docker-test.sh --coverage         # PCOV coverage report (text)
#   tools/docker-test.sh --no-pcov --php 8.5  # skip PCOV when it does not compile
#   tools/docker-test.sh --rebuild          # force an image rebuild
#
# Every remaining argument is passed to PHPUnit, e.g.
#   tools/docker-test.sh --filter HttpClientTest
#
# Environment pass-through: TYPECHO_TEST_SQLITE_ADAPTER, TYPECHO_ROOT.
#
# Mirrors for restricted networks (used at image build time):
#   PHP_IMAGE=docker.m.daocloud.io/library/php tools/docker-test.sh
#   PHPUNIT_URL=https://<mirror>/phpunit-9.6.38.phar tools/docker-test.sh
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CONTEXT="$ROOT/tools/docker/phpunit"

PHP_VERSION="${PHP_VERSION:-8.2}"
ENABLE_PCOV="${ENABLE_PCOV:-1}"
ENABLE_DB_DRIVERS="${ENABLE_DB_DRIVERS:-0}"
COVERAGE=0
REBUILD=0

usage() {
    sed -n '2,15p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

while [ $# -gt 0 ]; do
    case "$1" in
        --php)
            PHP_VERSION="$2"
            shift 2
            ;;
        --coverage)
            COVERAGE=1
            shift
            ;;
        --no-pcov)
            ENABLE_PCOV=0
            shift
            ;;
        --db-drivers)
            ENABLE_DB_DRIVERS=1
            shift
            ;;
        --rebuild)
            REBUILD=1
            shift
            ;;
        --help|-h)
            usage
            exit 0
            ;;
        --)
            shift
            break
            ;;
        *)
            break
            ;;
    esac
done

if [ "$COVERAGE" = 1 ] && [ "$ENABLE_PCOV" = 0 ]; then
    echo "error: --coverage needs PCOV, but --no-pcov was given" >&2
    exit 1
fi

if ! command -v docker >/dev/null 2>&1; then
    echo "error: docker is required" >&2
    exit 1
fi

TAG="typecho-phpunit:php${PHP_VERSION}"

if [ "$ENABLE_DB_DRIVERS" = 1 ]; then
    TAG="${TAG}-db"
fi

if [ "$REBUILD" = 1 ] || ! docker image inspect "$TAG" >/dev/null 2>&1; then
    echo "Building $TAG (PHP $PHP_VERSION, pcov=$ENABLE_PCOV)..." >&2

    build_args=(
        --build-arg "PHP_VERSION=$PHP_VERSION"
        --build-arg "ENABLE_PCOV=$ENABLE_PCOV"
        --build-arg "ENABLE_DB_DRIVERS=$ENABLE_DB_DRIVERS"
    )

    if [ -n "${PHP_IMAGE:-}" ]; then
        build_args+=(--build-arg "PHP_IMAGE=$PHP_IMAGE")
    fi

    if [ -n "${PHPUNIT_URL:-}" ]; then
        build_args+=(--build-arg "PHPUNIT_URL=$PHPUNIT_URL")
    fi

    docker build "${build_args[@]}" -t "$TAG" "$CONTEXT"
fi

run_args=(--rm -v "$ROOT":/app -w /app)

if [ -n "${TYPECHO_TEST_SQLITE_ADAPTER:-}" ]; then
    run_args+=(-e TYPECHO_TEST_SQLITE_ADAPTER)
fi

if [ -n "${TYPECHO_ROOT:-}" ]; then
    run_args+=(-e TYPECHO_ROOT)
fi

phpunit_args=("$@")

if [ "$COVERAGE" = 1 ]; then
    phpunit_args+=(--coverage-text --coverage-filter var)
fi

# Empty array expansion trips `set -u` on bash 3.2, so branch instead
if [ ${#phpunit_args[@]} -eq 0 ]; then
    exec docker run "${run_args[@]}" "$TAG"
fi

exec docker run "${run_args[@]}" "$TAG" "${phpunit_args[@]}"
