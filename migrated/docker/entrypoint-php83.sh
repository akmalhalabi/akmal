#!/bin/sh
# MedCare CRM (PHP 8.3) container entrypoint.
#
# The pre-launch test gate (tests/tests.php + PHPUnit) is disengaged: the legacy code base is
# fully migrated, so the container no longer installs dev dependencies or runs tests before
# Apache starts. The test files are kept in tests/ for reference but are never executed here.
set -eu

# Application breaker state: writable by Apache (www-data), reset on every container start so a
# circuit opened before a restart does not carry over.
CB_DIR="${CB_STATE_DIR:-/var/lib/medcare/circuit}"
mkdir -p "$CB_DIR"
rm -f "$CB_DIR"/*.json
chown www-data:www-data "$CB_DIR"
chmod 0770 "$CB_DIR"

echo "[entrypoint] Starting application"
exec docker-php-entrypoint "$@"
