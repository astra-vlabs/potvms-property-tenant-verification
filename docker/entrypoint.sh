#!/bin/sh
# POTVMS container entrypoint. One image, three roles (see docker-compose.yml):
#   web          write the settings file, migrate, load the demo data once, serve on :8000
#   worker       php bin/worker.php (registrations, password resets, queued mail; chain anchors when on)
#   scheduler    php bin/cron.php all every 15 minutes (expiries, notices, statistics, backups)
# and, with the chain profile (docker compose --profile chain up --build; docs/setup-docker.md), in the
# chain-tools image:
#   chain-setup  deploy the contracts, seed the demo register on chain, index it, switch the chain layer on
# Anything else is run as a command, e.g.  docker compose run --rm app vendor/bin/phpunit
set -e
cd /app

case "$1" in
    web)
        php docker/make-env.php
        php docker/wait-for-db.php
        php database/migrate.php --create-database
        if [ ! -f /var/lib/potvms/seeded ]; then
            php database/seed.php
            touch /var/lib/potvms/seeded
        fi
        echo "POTVMS is running on ${APP_URL:-http://localhost:8000} (demo password: Demo-Pass-2026)"
        exec php -S 0.0.0.0:8000 -t public public/index.php
        ;;
    worker)
        php docker/wait-for-db.php
        exec php bin/worker.php
        ;;
    scheduler)
        php docker/wait-for-db.php
        while true; do
            php bin/cron.php all || echo "cron run failed; retrying in 15 minutes"
            sleep 900
        done
        ;;
    chain-setup)
        php docker/wait-for-db.php
        exec php docker/chain-setup.php
        ;;
    *)
        exec "$@"
        ;;
esac
