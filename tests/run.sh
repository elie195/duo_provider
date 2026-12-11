#!/bin/sh
# Run the PHPUnit suite in Docker on PHP 7.4 (the version ownCloud 10 runs on).
#
#   sh tests/run.sh                 # whole suite
#   sh tests/run.sh --filter GetClient
#
# Files are moved with `docker cp` rather than bind mounts so the same script
# works on CI runners that talk to a remote Docker daemon. Test dependencies
# go to tests/vendor (gitignored); the app's own vendor/ is never touched.
set -eu

ROOT=$(cd "$(dirname "$0")/.." && pwd)
PHP_IMAGE=${PHP_IMAGE:-php:7.4-cli}
COMPOSER_IMAGE=${COMPOSER_IMAGE:-composer:2}
SUFFIX=$$
COMPOSER_CT="duo-tests-composer-$SUFFIX"
PHPUNIT_CT="duo-tests-phpunit-$SUFFIX"

cleanup() {
    docker rm -f "$COMPOSER_CT" "$PHPUNIT_CT" >/dev/null 2>&1 || true
}
trap cleanup EXIT

if [ ! -f "$ROOT/tests/vendor/bin/phpunit" ]; then
    echo "Installing test dependencies into tests/vendor..."
    docker create --name "$COMPOSER_CT" -w /tests "$COMPOSER_IMAGE" \
        composer install --no-interaction --no-progress >/dev/null
    docker cp "$ROOT/tests" "$COMPOSER_CT:/"
    docker start -a "$COMPOSER_CT"
    docker cp "$COMPOSER_CT:/tests/vendor" "$ROOT/tests/vendor"
    docker cp "$COMPOSER_CT:/tests/composer.lock" "$ROOT/tests/composer.lock"
fi

docker create --name "$PHPUNIT_CT" -w /app "$PHP_IMAGE" \
    php tests/vendor/bin/phpunit -c tests/phpunit.xml "$@" >/dev/null
docker cp "$ROOT/." "$PHPUNIT_CT:/app"
docker start -a "$PHPUNIT_CT"
