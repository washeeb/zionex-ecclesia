#!/bin/sh
# Every start: the keys checked, the database structure brought up to date, settings cached. Safe to run again.
set -eu
cd /var/www/server

# Zoe reads its settings from the environment (installer/docker/.env); an empty .env keeps artisan quiet.
[ -f .env ] || { touch .env; chown www-data:www-data .env; }

made=""
if [ -z "${APP_KEY:-}" ]; then
    APP_KEY="$(php artisan key:generate --show --no-interaction)"; export APP_KEY; made="${made}APP_KEY=${APP_KEY}\n"
fi
if [ -z "${ZIONEX_AUDIT_KEY:-}" ]; then
    ZIONEX_AUDIT_KEY="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"; export ZIONEX_AUDIT_KEY; made="${made}ZIONEX_AUDIT_KEY=${ZIONEX_AUDIT_KEY}\n"
fi
if [ -n "$made" ]; then
    echo "=================================================================="
    echo "Keys were made for this start. Copy these lines into installer/docker/.env NOW and keep them;"
    echo "they must never change (one reads stored secrets, the other checks the audit trail):"
    printf "  %b" "$made"
    echo "Until they are in .env, a restart makes new ones and Zoe cannot read what it stored."
    echo "=================================================================="
fi
if [ "$(printf %s "${BACKUP_PASSPHRASE:-}" | wc -c)" -lt 12 ]; then
    echo "WARNING: BACKUP_PASSPHRASE is not set: no backup can be made until it is (12 or more characters, written down,"
    echo "kept away from the server) in installer/docker/.env."
fi

until php artisan db:show --no-interaction >/dev/null 2>&1; do echo "Waiting for the database…"; sleep 2; done
php artisan migrate --force --no-interaction
php artisan storage:link --no-interaction >/dev/null 2>&1 || true
php artisan optimize --no-interaction
chown -R www-data:www-data storage bootstrap/cache

# supervisord and its programs (php-fpm keeps the environment: clear_env = no) inherit everything exported here.
exec "$@"
