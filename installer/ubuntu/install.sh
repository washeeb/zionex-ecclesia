#!/usr/bin/env bash
# ZionEX Zoe: one-command installation on a plain Ubuntu 24.04 server, doing what the installation guide describes by
# hand. Safe to run again: that is how an update is installed (a backup is made first, .env and the files are kept).
#
#   sudo bash install.sh --zip ~/zionex-zoe-<version>-<church>-<build>.zip [--domain church.example.org --email you@example.org]
#   An update keeps the internet name (and e-mail) of the last install when --domain is left out; --no-domain drops it.
#   Shared server (several small churches on one server, each on its own internet name):
#   sudo bash install.sh --zip <release>.zip --instance gracechapel --domain grace.example.org --email you@example.org
#
# Always https (Caddy): with --domain a free Let's Encrypt certificate (the member app and passkeys need it); without it
# the server's own certificate for its address on the network, which each device trusts once.
set -euo pipefail

SLUG="zionex-zoe" # the product's name in folder, service and site names
ZIP=""; SRC=""; DOMAIN=""; EMAIL=""; NO_DOMAIN=0; DIR=""; INSTANCE=""; CI_MODE=0; PHP_V="8.4"; PG_MAJOR=17; SKIP_BACKUP=0
while [ $# -gt 0 ]; do
  case "$1" in
    --zip) ZIP="$2"; shift 2 ;;
    --source) SRC="$2"; shift 2 ;;          # an extracted release or a source checkout (a folder holding server/)
    --domain) DOMAIN="$2"; shift 2 ;;
    --email) EMAIL="$2"; shift 2 ;;
    --no-domain) NO_DOMAIN=1; shift ;;       # an update that moves from an internet name back to the network address
    --dir) DIR="$2"; shift 2 ;;
    --instance) INSTANCE="$2"; shift 2 ;;    # shared server: one separate copy per church (own folder, database, user, internet name)
    --ci) CI_MODE=1; shift ;;                # automated test: localhost only, no firewall, no questions at the end
    --skip-backup) SKIP_BACKUP=1; shift ;;   # updates only: no backup first (not recommended)
    -h|--help) sed -n '2,12p' "$0"; exit 0 ;;
    *) echo "Unknown option $1"; exit 1 ;;
  esac
done

say() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
die() { printf '\n\033[1;31mStopped: %s\033[0m\n' "$*"; exit 1; }
trap 'printf "\n\033[1;31mStopped: an unexpected error on line %s of install.sh (running it again is safe).\033[0m\n" "$LINENO"' ERR
set_env() { # replace KEY=... in .env, or add it
  if grep -q "^$1=" .env; then sed -i "s|^$1=.*|$1=$2|" .env; else printf '\n%s=%s\n' "$1" "$2" >> .env; fi
}
[ "$(id -u)" -eq 0 ] || die "run it with sudo"
[ -n "$ZIP$SRC" ] || die "give --zip <release.zip> (or --source <folder>)"
command -v systemctl >/dev/null || die "this script needs systemd (a normal Ubuntu server); for containers use installer/docker"
. /etc/os-release
[ "${ID:-}" = "ubuntu" ] || die "this script is for Ubuntu (24.04 recommended)"
DOMAIN="$(echo "$DOMAIN" | tr 'A-Z' 'a-z')"

# One server per church is the standard. A shared server holds several small churches, each its own copy: own folder,
# database, system user (so one cannot read another's files or backups), PHP workers, internet name and licence.
if [ -n "$INSTANCE" ]; then
  INSTANCE="$(echo "$INSTANCE" | tr 'A-Z' 'a-z')"
  echo "$INSTANCE" | grep -Eq '^[a-z0-9][a-z0-9-]{0,19}$' || die "--instance: 1-20 lowercase letters, digits or dashes (for example: gracechapel)"
  [ -n "$DOMAIN" ] || die "a shared-server copy needs its own internet name: add --domain (for example grace.example.org)"
  SLUG="${SLUG}-${INSTANCE}"
  DB_NAME="zoe_$(echo "$INSTANCE" | tr '-' '_')"
  APP_USER="$SLUG"
  FPM_SOCK="/run/php/${SLUG}.sock"
else
  DB_NAME="zoe"; APP_USER="www-data"; FPM_SOCK="/run/php/php${PHP_V}-fpm.sock"
fi
DIR="${DIR:-/var/www/${SLUG}}"
ART() { (cd "$DIR/server" && sudo -u "$APP_USER" php artisan "$@"); } # as the user PHP runs as, so its files stay its own

# An update without --domain keeps the internet name of the last install (the address in .env) and its e-mail.
if [ -z "$DOMAIN" ] && [ "$NO_DOMAIN" = 0 ] && [ "$CI_MODE" = 0 ] && [ -f "${DIR}/server/.env" ]; then
  PREV="$(sed -n 's|^APP_URL=https://\([^/:]*\).*|\1|p' "${DIR}/server/.env" | tail -1 | tr 'A-Z' 'a-z')"
  if echo "$PREV" | grep -q '\.' && ! echo "$PREV" | grep -Eq '^[0-9.]+$' && [ "$PREV" != "localhost" ]; then
    DOMAIN="$PREV"
    [ -n "$EMAIL" ] || EMAIL="$(sed -n 's|^[[:space:]]*email[[:space:]]\+\([^[:space:]]*\).*|\1|p' /etc/caddy/Caddyfile 2>/dev/null | head -1)"
    echo "Keeping the internet name of the last install: ${DOMAIN} (add --no-domain to use only this server's address)."
  fi
fi

LAN_IP="$(hostname -I | awk '{print $1}')"
HOST="$(hostname -s | tr 'A-Z' 'a-z')"
if [ -n "$DOMAIN" ]; then SITES="$DOMAIN"; FIRST="$DOMAIN"
elif [ "$CI_MODE" = 1 ]; then SITES="localhost"; FIRST="localhost"
else SITES="${LAN_IP}, ${HOST}"; FIRST="$LAN_IP"
fi
CADDY_DATA="/var/lib/caddy/.local/share/caddy"

say "1/9 Packages: PHP ${PHP_V}, PostgreSQL ${PG_MAJOR}, Caddy (why: the server's building blocks, from their official sources)"
export DEBIAN_FRONTEND=noninteractive
# A package source updating its mirrors answers "File has unexpected size … Mirror sync in progress?": tried again a
# few times. PHP's source (packages.sury.org) does that for up to an hour after each hourly publish, so when only it
# fails and PHP is already installed, an update carries on with the PHP it has; a first install stops.
only_php_source_failed() {
  local errs others
  errs="$(grep '^E: ' "$1" | grep -v 'Some index files failed to download' || true)"
  others="$(printf '%s\n' "$errs" | grep -v 'packages.sury.org' | grep -v '^$' || true)"
  [ -n "$errs" ] && [ -z "$others" ]
}
apt_update() {
  local log=/tmp/zionex-zoe-apt-update.log
  for try in 1 2 3 4; do
    if apt-get update -q 2>&1 | tee "$log"; then return 0; fi
    [ "$try" = 4 ] && break
    echo "A package source was busy updating; trying again in 30 seconds."; sleep 30
  done
  if only_php_source_failed "$log" && dpkg -s "php${PHP_V}-fpm" >/dev/null 2>&1; then
    echo "Note: PHP's package source (packages.sury.org) is in the middle of an update. PHP ${PHP_V} is already installed, so the"
    echo "installation carries on with it; PHP's own updates come the next time the installer or the server's updates run."
    return 0
  fi
  die "could not read the package sources (one was busy updating). Wait a few minutes and run the installer again."
}
apt_update
apt-get install -y -q curl ca-certificates gnupg unzip rsync cron debian-keyring debian-archive-keyring apt-transport-https
if [ ! -f /usr/share/keyrings/debsuryorg-archive-keyring.gpg ]; then
  curl -fsSL --retry 5 --retry-all-errors --retry-delay 5 https://packages.sury.org/debsuryorg-archive-keyring.deb -o /tmp/debsuryorg-archive-keyring.deb \
    || die "could not reach packages.sury.org for PHP's signing key. Wait a few minutes and run the installer again."
  dpkg -i /tmp/debsuryorg-archive-keyring.deb >/dev/null
fi
echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ ${VERSION_CODENAME} main" > /etc/apt/sources.list.d/php.list
install -d /usr/share/postgresql-common/pgdg
curl -fsSL --retry 5 --retry-all-errors --retry-delay 5 https://www.postgresql.org/media/keys/ACCC4CF8.asc -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc
echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt ${VERSION_CODENAME}-pgdg main" > /etc/apt/sources.list.d/pgdg.list
curl -fsSL --retry 5 --retry-all-errors --retry-delay 5 https://dl.cloudsmith.io/public/caddy/stable/gpg.key | gpg --dearmor --yes -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
curl -fsSL --retry 5 --retry-all-errors --retry-delay 5 https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt -o /etc/apt/sources.list.d/caddy-stable.list
apt_update
apt-get install -y -q caddy "php${PHP_V}-fpm" "php${PHP_V}-cli" "php${PHP_V}-pgsql" "php${PHP_V}-intl" "php${PHP_V}-bcmath" "php${PHP_V}-mbstring" \
  "php${PHP_V}-xml" "php${PHP_V}-curl" "php${PHP_V}-zip" "php${PHP_V}-gd" "postgresql-${PG_MAJOR}" "postgresql-client-${PG_MAJOR}"

say "2/9 The software in ${DIR}"
mkdir -p "$DIR"
if [ -n "$ZIP" ]; then
  # Emptied first: unzip only adds and overwrites, so files a newer release deleted would stay behind.
  rm -rf "/tmp/${SLUG}-release"
  unzip -oq "$ZIP" -d "/tmp/${SLUG}-release"
  SRC="$(dirname "$(find "/tmp/${SLUG}-release" -maxdepth 3 -name artisan -path '*server/artisan' | head -1)")/.."
fi
[ -f "$SRC/server/artisan" ] || die "no server/artisan in the release"
[ -f "$SRC/server/vendor/autoload.php" ] || [ -f "$DIR/server/vendor/autoload.php" ] \
  || die "the release has no PHP libraries (vendor/): use the release ZIP from SyncLytics, which carries them"
# An update: the scheduled tasks pause while the code is replaced (a task starting halfway through finds files missing).
CRON_FILE="/etc/cron.d/${SLUG}"
CRON_PAUSED="/root/${SLUG}.cron.paused"
if [ -f "$CRON_FILE" ]; then
  say "   Pausing scheduled tasks during the update (why: so none starts while files are replaced)"
  mv -f "$CRON_FILE" "$CRON_PAUSED"
  trap 'if [ -f "$CRON_PAUSED" ] && [ ! -f "$CRON_FILE" ]; then mv -f "$CRON_PAUSED" "$CRON_FILE"; fi' EXIT # put back if the update stops
  for i in $(seq 1 180); do
    pgrep -u "$APP_USER" -f "artisan (schedule:run|zoe:|licence:)" >/dev/null 2>&1 || break
    [ "$i" = 1 ] && say "   Waiting for running tasks to finish (a backup can take a few minutes)"
    sleep 5
  done
fi
# An update: back up first, with the version still installed, so a failed update can be undone.
if [ -f "$DIR/server/.env" ] && [ -f "$DIR/server/artisan" ] && [ "$SKIP_BACKUP" != 1 ]; then
  say "   Backing up before the update (why: so the update can be undone)"
  ART zoe:backup --by="Before the update" --no-interaction \
    || die "the backup before the update failed, so nothing was changed. Fix it (Church › Backups says why), or run again with --skip-backup after taking a backup yourself"
fi
# Code is replaced; .env and storage (uploads, recordings, backups, logs) are kept.
rsync -a --delete --exclude '.env' --exclude '.env.from-backup' --exclude 'storage/' --exclude 'vendor/' "$SRC/server/" "$DIR/server/"
if [ -f "$SRC/server/vendor/autoload.php" ]; then rsync -a --delete "$SRC/server/vendor/" "$DIR/server/vendor/"; fi
mkdir -p "$DIR/server/storage/app/private" "$DIR/server/storage/app/public" "$DIR/server/storage/app/backups" \
  "$DIR/server/storage/framework/"{cache,sessions,views} "$DIR/server/storage/logs" "$DIR/server/bootstrap/cache"
cd "$DIR/server"
if [ -n "$INSTANCE" ] && ! id -u "$APP_USER" >/dev/null 2>&1; then
  useradd --system --home-dir "$DIR" --shell /usr/sbin/nologin "$APP_USER"
fi

say "3/9 The database (why: everything the church records lives here)"
pg_lsclusters -h | awk -v v="${PG_MAJOR}" '$1==v && $2=="main"' | grep -q . || pg_createcluster "${PG_MAJOR}" main >/dev/null
pg_ctlcluster "${PG_MAJOR}" main start 2>/dev/null || true
PG_PORT="$(pg_lsclusters -h | awk -v v="${PG_MAJOR}" '$1==v && $2=="main" {print $3}')"; PG_PORT="${PG_PORT:-5432}"
PSQL="sudo -u postgres psql -p ${PG_PORT}"
if [ ! -f .env ]; then
  DB_PASS="$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)"
  # CREATEDB: the weekly restore drill puts the newest backup into a scratch database and drops it again.
  $PSQL -qc "DO \$\$BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname='${DB_NAME}') THEN CREATE ROLE ${DB_NAME} LOGIN PASSWORD '${DB_PASS}' CREATEDB; ELSE ALTER ROLE ${DB_NAME} PASSWORD '${DB_PASS}' CREATEDB; END IF; END\$\$;"
  $PSQL -tc "SELECT 1 FROM pg_database WHERE datname='${DB_NAME}'" | grep -q 1 || sudo -u postgres createdb -p "${PG_PORT}" -O "${DB_NAME}" "${DB_NAME}"
  cp .env.example .env
  sed -i -e "s|^APP_ENV=.*|APP_ENV=production|" -e "s|^APP_DEBUG=.*|APP_DEBUG=false|" -e "s|^LOG_LEVEL=.*|LOG_LEVEL=warning|" \
    -e "s|^DB_DATABASE=.*|DB_DATABASE=${DB_NAME}|" -e "s|^DB_USERNAME=.*|DB_USERNAME=${DB_NAME}|" -e "s|^DB_PASSWORD=.*|DB_PASSWORD=${DB_PASS}|" \
    -e "s|^DB_PORT=.*|DB_PORT=${PG_PORT}|" -e "s|^BACKUP_PG_BIN=.*|BACKUP_PG_BIN=/usr/lib/postgresql/${PG_MAJOR}/bin|" .env
  NEW_INSTALL=1
else
  NEW_INSTALL=0
fi
chown root:"$APP_USER" .env && chmod 660 .env # PHP reads it; the key commands below add to it
# Every run (also updates): the https address and secure cookies.
set_env APP_URL "https://${FIRST}"
set_env SESSION_SECURE_COOKIE true
chown -R "$APP_USER:$APP_USER" storage bootstrap/cache
chmod -R o-rwx storage # uploads, recordings, backups and logs: only this copy

say "4/9 Keys (made once, never changed: they are in every backup)"
grep -q '^APP_KEY=base64' .env || ART key:generate --force --no-interaction
ART zoe:audit-key --no-interaction
PASSPHRASE_OUT="$(ART zoe:backup:key --no-interaction)"
chmod 640 .env

say "5/9 Database structure"
ART migrate --force --no-interaction
[ -f public/app-build/index.html ] || die "the release has no screens (public/app-build): use the release ZIP from SyncLytics"
ART storage:link --no-interaction >/dev/null 2>&1 || true
ART optimize --no-interaction

say "6/9 Web server (Caddy + PHP-FPM, https only)"
if ss -ltnpH '( sport = :80 or sport = :443 )' | grep -v caddy | grep -q .; then
  die "another program uses port 80 or 443: $(ss -ltnpH '( sport = :80 or sport = :443 )' | grep -v caddy | head -1)"
fi
# Sermon audio for the podcast: up to PODCAST_MAX_MB (200) per file, so PHP and Caddy take 210 MB.
sed -i -e 's/^upload_max_filesize.*/upload_max_filesize = 200M/' -e 's/^post_max_size.*/post_max_size = 210M/' -e 's/^max_input_time.*/max_input_time = 600/' \
  -e 's/^memory_limit.*/memory_limit = 512M/' -e 's|^;\?date.timezone.*|date.timezone = Africa/Accra|' "/etc/php/${PHP_V}/fpm/php.ini"
cat > "/etc/php/${PHP_V}/fpm/conf.d/99-zionex-speed.ini" <<'INI'
opcache.enable=1
opcache.memory_consumption=192
opcache.interned_strings_buffer=16
opcache.max_accelerated_files=20000
opcache.validate_timestamps=1
opcache.revalidate_freq=60
realpath_cache_size=4096K
realpath_cache_ttl=600
INI
usermod -aG www-data caddy # to reach PHP-FPM's socket
MEM_MB=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)
FPM_CHILDREN=$(( MEM_MB / 2 / 80 )); [ "$FPM_CHILDREN" -lt 6 ] && FPM_CHILDREN=6; [ "$FPM_CHILDREN" -gt 24 ] && FPM_CHILDREN=24
if [ -n "$INSTANCE" ]; then
  cat > "/etc/php/${PHP_V}/fpm/pool.d/${SLUG}.conf" <<POOL
; Written by install.sh for the shared-server copy ${INSTANCE}.
[${SLUG}]
user = ${APP_USER}
group = ${APP_USER}
listen = ${FPM_SOCK}
listen.owner = caddy
listen.group = caddy
listen.mode = 0660
pm = ondemand
pm.max_children = ${FPM_CHILDREN}
pm.process_idle_timeout = 30s
pm.max_requests = 500
POOL
else
  sed -i -e "s|^;\?pm.max_children = .*|pm.max_children = ${FPM_CHILDREN}|" -e 's|^;\?pm.max_requests = .*|pm.max_requests = 500|' "/etc/php/${PHP_V}/fpm/pool.d/www.conf"
fi
GLOBAL="	admin off
	skip_install_trust"
[ "$CI_MODE" = 1 ] && GLOBAL="${GLOBAL}
	default_bind 127.0.0.1"
[ -n "$DOMAIN" ] && [ -n "$EMAIL" ] && GLOBAL="${GLOBAL}
	email ${EMAIL}"
TLS="	tls internal"; [ -n "$DOMAIN" ] && [ "$CI_MODE" = 0 ] && TLS=""
mkdir -p /etc/caddy/sites
if [ ! -f /etc/caddy/Caddyfile ] || ! grep -q 'import /etc/caddy/sites/\*.caddy' /etc/caddy/Caddyfile; then
  cat > /etc/caddy/Caddyfile <<CADDY
# Written by install.sh: each copy has its own site file in /etc/caddy/sites.
{
${GLOBAL}
}

import /etc/caddy/sites/*.caddy
CADDY
fi
{
  echo "# Written by install.sh for ${SLUG}: changes are lost on the next update."
  if [ -z "$DOMAIN" ] && [ "$CI_MODE" = 0 ]; then
    # Plain http only hands out this server's certificate (so devices can trust it) and sends everything else to https.
    cat <<CADDY

http://${LAN_IP}, http://${HOST} {
	handle /ca.crt {
		root * ${CADDY_DATA}/pki/authorities/local
		rewrite * /root.crt
		header Content-Type application/x-x509-ca-cert
		file_server
	}
	handle {
		redir https://{host}{uri} permanent
	}
}
CADDY
  fi
  cat <<CADDY

${SITES} {
${TLS}
	root * ${DIR}/server/public
	encode zstd gzip
	request_body {
		max_size 210MB
	}
	header -Server
	# The screens' files change name with each release, so browsers keep them for a year.
	@versioned path /app-build/assets/*
	header @versioned Cache-Control "public, max-age=31536000, immutable"
	# Hidden files (.env, .user.ini and the like) never leave the server.
	@hidden {
		path_regexp /\\.
		not path /.well-known/*
	}
	handle @hidden {
		respond 404
	}
	handle {
		php_fastcgi unix/${FPM_SOCK} {
			read_timeout 600s
		}
		file_server
	}
}
CADDY
} > "/etc/caddy/sites/${SLUG}.caddy"
caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile >/dev/null 2>&1 || { caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile; die "the web server settings are not valid (see above)"; }
systemctl restart "php${PHP_V}-fpm"
systemctl enable caddy >/dev/null 2>&1
systemctl restart caddy

say "7/9 Scheduler (why: messages, payments, receipts, the licence check-in and the nightly backup run on it)"
echo "* * * * * ${APP_USER} cd ${DIR}/server && php artisan schedule:run >> /dev/null 2>&1" > "$CRON_FILE"
rm -f "$CRON_PAUSED"

say "8/9 Certificate and firewall"
if [ -z "$DOMAIN" ]; then
  ROOT="${CADDY_DATA}/pki/authorities/local/root.crt"
  for _ in $(seq 1 30); do [ -f "$ROOT" ] && break; sleep 2; done
  [ -f "$ROOT" ] || die "the web server did not start: see journalctl -u caddy"
  cp "$ROOT" "/usr/local/share/ca-certificates/${SLUG}-${HOST}.crt" && update-ca-certificates >/dev/null
fi
if [ "$CI_MODE" = 0 ] && command -v ufw >/dev/null; then
  SSH_PORT="$( { sshd -T 2>/dev/null || true; } | awk '/^port /{print $2; exit}')"
  [ -n "$SSH_PORT" ] || SSH_PORT="$( { systemctl show ssh.socket -p Listen 2>/dev/null || true; } | grep -oE '[0-9]+ \(Stream\)' | head -1 | cut -d' ' -f1 || true)"
  ufw allow "${SSH_PORT:-22}/tcp" >/dev/null
  ufw allow 80/tcp >/dev/null && ufw allow 443/tcp >/dev/null && ufw allow 443/udp >/dev/null
  ufw --force enable >/dev/null
fi

say "9/9 Check"
OK=0
for _ in $(seq 1 30); do
  if [ -n "$DOMAIN" ]; then
    curl -fsk --resolve "${DOMAIN}:443:127.0.0.1" "https://${DOMAIN}/up" >/dev/null 2>&1 && { OK=1; break; }
  else
    curl -fs "https://${FIRST}/up" >/dev/null 2>&1 && { OK=1; break; }
  fi
  sleep 2
done
[ "$OK" = 1 ] || die "Zoe does not answer on https://${FIRST}/up: see ${DIR}/server/storage/logs/laravel.log and journalctl -u caddy"
say "Done: Zoe answers at https://${FIRST}/app/"
[ -z "$DOMAIN" ] && [ "$CI_MODE" = 0 ] && echo "   Other computers and phones: open http://${FIRST}/ca.crt once and trust it (installation guide)."
echo "$PASSPHRASE_OUT" | grep -q 'already set' || { echo; echo "$PASSPHRASE_OUT"; }
if [ "$NEW_INSTALL" = 1 ] && [ "$CI_MODE" = 0 ]; then
  say "Last step: the church and its first super admin"
  read -rp "The church or denomination's name: " CHURCH
  ART zoe:install "$CHURCH"
  read -rp "The super admin's e-mail address: " OWNER_EMAIL
  read -rp "The super admin's full name: " OWNER_NAME
  ART zoe:super-admin "$OWNER_EMAIL" "$OWNER_NAME"
  echo "Next: send the installation code above to SyncLytics for the licence key, then enter it under Church › Licence."
fi
