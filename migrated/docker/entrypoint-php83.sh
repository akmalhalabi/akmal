#!/bin/sh
# MedCare CRM (PHP 8.3) container entrypoint.
#
# Runs the pre-launch test gate (tests/tests.php) BEFORE Apache starts. If the gate fails,
# the container exits non-zero and the application never goes live.
set -eu

APP_DIR=/var/www/html
cd "$APP_DIR"

# vendor/ is gitignored and the code is bind-mounted over the image, so dependencies cannot be
# baked in at build time. Install them (including dev: PHPUnit is a require-dev package) if missing.
if [ ! -f vendor/bin/phpunit ]; then
    echo "[entrypoint] vendor/bin/phpunit not found - running composer install"
    composer install --no-interaction --no-progress --prefer-dist
fi

echo "[entrypoint] Running pre-launch test gate"
if ! php tests/tests.php; then
    echo "[entrypoint] Pre-launch test gate failed - refusing to start Apache." >&2
    exit 1
fi

echo "[entrypoint] Gate passed - starting application"
exec docker-php-entrypoint "$@"
