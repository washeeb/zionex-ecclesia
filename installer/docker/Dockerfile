# ZionEX Zoe in Docker (installation guide, the Docker chapter). Built from a release: the folder holding server/,
# with its PHP libraries (vendor/) and screens (public/app-build), as the release ZIP from SyncLytics carries them.
#   unzip zionex-zoe-<version>-<church>-<build>.zip -d zoe && cd zoe
#   docker compose -f installer/docker/docker-compose.yml up -d --build
FROM php:8.4-fpm-bookworm
ARG PG_MAJOR=17
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends nginx supervisor curl ca-certificates gnupg libicu-dev libpq-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
        libicu72 libpq5 libzip4 libpng16-16 libjpeg62-turbo libfreetype6; \
    install -d /usr/share/postgresql-common/pgdg; \
    curl -fsSL --retry 5 --retry-all-errors --retry-delay 5 https://www.postgresql.org/media/keys/ACCC4CF8.asc -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc; \
    echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt bookworm-pgdg main" > /etc/apt/sources.list.d/pgdg.list; \
    apt-get update; apt-get install -y --no-install-recommends postgresql-client-${PG_MAJOR}; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql intl bcmath zip gd opcache pcntl; \
    apt-get purge -y --auto-remove libicu-dev libpq-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev gnupg; \
    rm -rf /var/lib/apt/lists/*; \
    # The licence is tied to the database cluster here, not to an image that changes with each update.
    rm -f /etc/machine-id /var/lib/dbus/machine-id
COPY installer/docker/php.ini /usr/local/etc/php/conf.d/zoe.ini
COPY installer/docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-zoe.conf
COPY installer/docker/nginx.conf /etc/nginx/sites-available/default
COPY installer/docker/supervisord.conf /etc/supervisor/conf.d/zoe.conf
COPY installer/docker/entrypoint.sh /usr/local/bin/zoe-entrypoint
WORKDIR /var/www/server
COPY --chown=www-data:www-data server /var/www/server
RUN set -eux; \
    test -f vendor/autoload.php || { echo 'No PHP libraries (vendor/): build from the release ZIP from SyncLytics.'; exit 1; }; \
    test -f public/app-build/index.html || { echo 'No screens (public/app-build): build from the release ZIP from SyncLytics.'; exit 1; }; \
    chmod +x /usr/local/bin/zoe-entrypoint; rm -f .env; \
    mkdir -p storage/app/private storage/app/public storage/app/backups storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache; \
    chown -R www-data:www-data storage bootstrap/cache
ENV BACKUP_PG_BIN=/usr/lib/postgresql/${PG_MAJOR}/bin
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s CMD curl -fs http://localhost/up || exit 1
ENTRYPOINT ["zoe-entrypoint"]
CMD ["supervisord", "-n", "-c", "/etc/supervisor/supervisord.conf"]
