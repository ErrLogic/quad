#!/bin/sh
set -e

cd /var/www/html

# Runs as root so it can fix ownership on freshly created volumes; every
# artisan call below drops to app, so nothing under storage/ ends up root-owned
# and unwritable by the php-fpm workers.
artisan() {
    su-exec app php artisan "$@"
}

# The sqlite file is the app's whole database. It lives on a volume outside the
# code tree so that image updates cannot clobber it, and it does not exist on a
# fresh volume — migrate would fail without this.
DB_FILE="${DB_DATABASE:-/data/database.sqlite}"

if [ ! -f "${DB_FILE}" ]; then
    echo "==> Creating ${DB_FILE}"
    mkdir -p "$(dirname "${DB_FILE}")"
    touch "${DB_FILE}"
fi

chown -R app:app "$(dirname "${DB_FILE}")" storage bootstrap/cache

if [ -z "${APP_KEY}" ] && ! grep -q '^APP_KEY=base64:' .env 2>/dev/null; then
    echo "==> Generating APP_KEY"
    artisan key:generate --force --no-interaction
fi

# Boot tasks run on every container start, so they have to be safe to repeat:
# migrate skips what it has run and holidays:sync upserts on (date, name). The
# marker keeps a restart from re-syncing the same month, and flock guards
# against a second copy of this container being started by hand.
if [ "${RUN_BOOT_TASKS:-true}" = "true" ]; then
    (
        flock 9

        echo "==> Running migrations"
        artisan migrate --force --no-interaction

        MARKER="storage/framework/.holidays-synced-$(date +%Y-%m)"

        if [ -f "${MARKER}" ]; then
            echo "==> Holidays already synced this month, skipping"
        else
            echo "==> Syncing holiday calendar"
            if artisan holidays:sync --no-interaction; then
                su-exec app touch "${MARKER}"
            else
                echo "!!! Holiday sync failed; the scheduler will retry on the 1st"
            fi
        fi
    ) 9>storage/framework/.boot.lock
fi

# bootstrap/cache is baked into the image, not mounted, so this re-runs against
# whatever env the container was actually started with.
if [ "${SKIP_OPTIMIZE:-false}" != "true" ]; then
    echo "==> Caching config, routes and views"
    artisan optimize
fi

echo "==> Starting nginx, php-fpm and the scheduler"

exec "$@"
