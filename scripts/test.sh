#!/usr/bin/env bash
# Runs the tests inside a throwaway Silverstripe project, as they need one. CI uses this too.
# Needs PHP (with intl, gd and mysqli), Composer and a MariaDB or MySQL server.
#
# Environment, all optional: DB_SERVER, DB_USER, DB_PASSWORD, DB_NAME, and HOST_DIR to keep
# the test project between runs. Arguments are passed to PHPUnit.
set -euo pipefail

module="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
host="${HOST_DIR:-$(mktemp -d)}"
mkdir -p "$host"
cd "$host"

cat > composer.json <<JSON
{
    "name": "local/activity-log-test-host",
    "type": "project",
    "repositories": [{ "type": "path", "url": "$module", "options": { "symlink": true } }],
    "require": {
        "bradtipper/silverstripe-activity-log": "*@dev",
        "silverstripe/recipe-cms": "^6",
        "dnadesign/silverstripe-elemental": "^6",
        "silverstripe/userforms": "^7"
    },
    "require-dev": { "phpunit/phpunit": "^11.3" },
    "autoload-dev": {
        "psr-4": { "BradTipper\\\\ActivityLog\\\\Tests\\\\": "vendor/bradtipper/silverstripe-activity-log/tests/" }
    },
    "minimum-stability": "dev",
    "prefer-stable": true,
    "config": { "allow-plugins": true }
}
JSON

cat > .env <<ENV
SS_DATABASE_CLASS="MySQLDatabase"
SS_DATABASE_SERVER="${DB_SERVER:-127.0.0.1}"
SS_DATABASE_USERNAME="${DB_USER:-root}"
SS_DATABASE_PASSWORD="${DB_PASSWORD:-root}"
SS_DATABASE_NAME="${DB_NAME:-activity_log_test}"
SS_ENVIRONMENT_TYPE="dev"
SS_BASE_URL="http://localhost"
ENV

composer update --no-interaction --no-progress --prefer-dist
vendor/bin/sake db:build --flush
SS_PHPUNIT_FLUSH=1 vendor/bin/phpunit --fail-on-warning --fail-on-risky \
    vendor/bradtipper/silverstripe-activity-log/tests "$@"
