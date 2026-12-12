# What a Zoe server needs (for the installation guide, part 12)

Each part adds what it needs from the server here, so the part 12 installation guide and installer are built from
this list and nothing is lost on the way. Each line says what to set and why.

## Release, licence and updates (part 12a)

- **Install the release ZIP from SyncLytics**, not a copy of the repository: it carries the screens and the PHP
  libraries, so installing needs no download, and its signed manifest is how Zoe knows it is a genuine copy. A
  guarded file changed by hand makes Zoe view only until the file is put back.
- **The scheduler every minute** (`* * * * * php artisan schedule:run`, as the user PHP runs as) runs the daily
  licence check-in at 03:15 besides the messages, payments and receipts jobs.
- **The server may reach SyncLytics' licence server over https** (the address is in the licence key). The check-in
  confirms the licence, brings a renewed key, and says when a new version is out (shown on the Licence page and the
  portal). A key that asks for check-ins and gets none goes to its grace period and then view only.

## Backups (part 12b)

- **The backup passphrase.** `php artisan zoe:backup:key` makes it once, in `.env` (`BACKUP_PASSPHRASE`), and shows
  it once. Write it down and keep it away from the server: every backup is encrypted with it, so without it none can
  be restored, and with it a stolen backup still reveals nothing without the file. The installers run it.
- **The audit trail key.** `php artisan zoe:audit-key` makes `ZIONEX_AUDIT_KEY` once. It is never changed (the trail
  is checked with it) and travels in every backup with the rest of `.env`. The installers run it.
- **PostgreSQL's own tools** (`pg_dump`, `pg_restore`, `psql`), the same major version as the database server or newer.
  On Ubuntu they come with PostgreSQL. On Windows set `BACKUP_PG_BIN` to their folder (usually
  `C:\Program Files\PostgreSQL\17\bin`). The Backups page says when they are not found.
- **The database user may create a database** (`CREATEDB`), for the weekly restore drill: the newest backup is put into
  a scratch database (`<database>_restore_drill`), its row counts compared, and the scratch database dropped. Without
  it the check still reads the backup back and says the drill did not run.
- **The scheduler** (above) makes the nightly backup at `BACKUP_TIME` (02:00) and the weekly check (Sunday 04:30).
- **Disk:** each backup is about the size of the database plus the files in `storage/app` (podcast audio and
  recordings are most of it). The newest `BACKUP_KEEP_LOCAL` (7) stay in `storage/app/backups`; allow 8 times one.
- **Keep a copy away from the building.** Staff with "Make, check and download backups" (owner, super admin, IT
  administrator) download one from Church › Backups; it stays encrypted. Off-site copies made by Zoe itself come later.
- **Restoring** is done on the server: `php artisan zoe:restore <file>` puts Zoe in maintenance mode, replaces the
  database and the files, and writes the backup's `.env` as `.env.from-backup` to compare keys.

## The installers (part 12b-2)

- **Ubuntu 24.04 server, one command:** `sudo bash installer/ubuntu/install.sh --zip <release>.zip --domain
  church.example.org --email you@example.org`, from the unpacked release. It installs PHP 8.4, PostgreSQL 17 and Caddy
  from their own sources, makes the database and its user (CREATEDB, for the weekly restore drill), the keys (shown
  once: the backup passphrase must be written down), the scheduler and the firewall (SSH, 80, 443). With `--domain`
  Caddy gets a free Let's Encrypt certificate (the member app and passkeys need https); without it the server's own
  certificate, which each device trusts once from `http://<address>/ca.crt`. Last it asks for the church's name and
  the first super admin.
- **Updates:** the same command with the new release ZIP. It pauses the scheduler, **makes a backup first** (stops and
  changes nothing if that fails), replaces the code, keeps `.env` and `storage/`, and brings the database structure
  up to date. The internet name of the last install is kept.
- **Several small churches on one server:** `--instance <name> --domain <its own name>` gives each its own folder,
  database, system user (one cannot read another's files or backups), PHP workers and licence.
- **Docker:** `installer/docker` (copy `.env.docker.example` to `.env`, fill it in, then `docker compose -f
  installer/docker/docker-compose.yml --profile https up -d --build`). Zoe answers on 127.0.0.1 only; Caddy in front
  does https. The keys made at the first start are printed once and must be copied into `.env` at once. Settings and
  data never go into the image (`Dockerfile.dockerignore`, checked in CI).

## Uploads (part 10c, the podcast)

Sermon audio is often 30 to 60 MB, and Zoe takes up to `PODCAST_MAX_MB` (200 by default). PHP's defaults are
2 MB per file and 8 MB per request.

- **PHP:** `upload_max_filesize` and `post_max_size` must be at least `PODCAST_MAX_MB`.
  - Zoe sets them itself in `public/.user.ini` (200M and 210M) for PHP-FPM and FastCGI, which covers nginx, IIS
    and Herd.
  - Under Apache with mod_php, Zoe sets them in `public/.htaccess`.
  - PHP's built-in server (`php artisan serve`) reads neither file, so set them in `php.ini`.
  - If `PODCAST_MAX_MB` is raised above 200, raise these to match.
- **The web server's own limit:**
  - nginx: `client_max_body_size 210m;` in the Zoe site. Its default of 1 MB refuses uploads before PHP sees them.
  - IIS: `maxAllowedContentLength` (bytes) in `web.config`.
  - Caddy: `request_body { max_size 210MB }`.
- **PHP's temporary upload folder must be writable** by the user PHP runs as (`upload_tmp_dir`, or the system temp
  folder). Without that, every upload fails with "unable to create a temporary file".
- **Disk:** audio is kept in `storage/app/podcast`. Allow about 50 MB per sermon, which comes to about 2.5 GB a year
  for weekly services. It must be in the backup.
- **The Podcast page warns** staff when the server still takes less than Zoe's limit, so a missed step shows up.

## Self-hosted streaming (part 10d, optional)

Only for churches that stream from their own server rather than YouTube, Cloudflare Stream or Mux. It needs upload
bandwidth: about 4 to 6 Mbit/s from the church for one stream, plus about 3 Mbit/s for each viewer the server sends
the video to.

- **MediaMTX** (MIT licence; one program for Linux, Windows and macOS, or a Docker image) on the same machine as Zoe.
  - Choose "the church's own media server" under Live services › Stream provider, give the player and streaming
    addresses, and save.
  - Zoe then shows the lines for `mediamtx.yml`: `authMethod: http` pointing at Zoe's `/media/own/auth`, the control
    API and playback server on 127.0.0.1, and recording on.
  - Paste them in and restart MediaMTX.
  - Run it as a service, so it starts with the machine.
- **Ports:**
  - RTMP 1935 must be open to the internet for the streaming software (OBS and the like).
  - HLS 8888 must be reached over https, because the church's pages are https and browsers refuse an http player
    inside them. Put it behind the web server: for example a `live.` subdomain with its own certificate, proxied to
    `127.0.0.1:8888`.
  - Keep 9996 (playback) and 9997 (control API) closed to the outside. Zoe reaches them on 127.0.0.1.
  - Zoe's lines turn off the servers it does not use (RTSP, WebRTC, SRT and MoQ). MediaMTX 1.22 otherwise opens MoQ
    on every network interface (8892 and 8893), and Windows asks whether to let it through the firewall.
  - Each line Zoe gives replaces the line with the same name in MediaMTX's own `mediamtx.yml`. They are single
    lines in its file, so search for each name and replace it.
- **Disk:**
  - MediaMTX records every stream (about 1.5 to 3 GB for a 90-minute service) and deletes its own copy after 30 days.
  - When staff keep a live service as a sermon, Zoe copies the recording into `storage/app/media`. That folder must
    be in the backup.
- **PHP:** fetching a recording runs after the page has answered, and can take minutes for a long service. Under
  PHP-FPM that uses a worker until it is done; no queue worker is needed.

## The live cast (part 10d, optional)

Live audio, for members with little data or on the move.

- Zoe plays any Icecast or Shoutcast stream (MP3 or AAC) that has an **https** address. Browsers and podcast apps
  play it directly.
- The church can use a radio host, or run **Icecast** itself. On Ubuntu that is `apt install icecast2`, behind the
  web server for https. The church's audio software (BUTT, OBS with an audio-only output, or a mixer with streaming)
  sends to it with Icecast's source password. Zoe never holds that password; it only plays the listening address.
- Bandwidth: about 64 to 128 kbit/s per listener.

## Cloud storage for podcast audio and recordings (part 10, optional)

A church can keep podcast audio and recordings in its own cloud storage instead of on the server: Amazon S3, or any
S3-compatible service (Cloudflare R2, Backblaze B2, Wasabi, DigitalOcean Spaces, or a church's own SeaweedFS or Garage server; not MinIO's free
server, which its makers archived in 2026 with no more security updates). Listeners and viewers then
download them from there, which spares the server's disk and internet connection. It is chosen in Media → File storage.

- **A private bucket and a key for it.** Make a bucket that is not public, and a key that may read and write only that
  bucket. Zoe gives listeners a link that works for 6 hours, so nothing needs to be public.
  - Cloudflare R2: the service address is `https://<account id>.r2.cloudflarestorage.com` and the region is `auto`.
  - Amazon S3: leave the service address empty and give the bucket's region, such as `eu-west-1`.
  - Others: the service address and region their dashboard shows.
- **The server's clock must be right.** The links are signed with the time; a clock several minutes out makes the
  storage refuse them. Keep time syncing on (Windows Time, or `systemd-timesyncd` / `chrony` on Ubuntu).
- **The server must reach the storage over https** (port 443 out).
- **Uploads still pass through the server.** The upload limits above still apply, and the server needs room in its
  temporary folder for one upload at a time.
- **Recordings pass through the server too.** A recording fetched from the media server is written to the server's
  disk first, then sent to the cloud storage and removed. Keep room for the longest service (about 2 GB for 90 minutes
  at 3 Mbps). If the storage refuses it, the recording stays on the server, and the sermon says why.
- **Moving files.** Files already kept stay where they are when the choice changes. "Move files" in the same screen
  moves them either way, one by one, after the person's screen has its answer; leave the cloud details in place while
  any file is still there.
- **Backups.** Files in the cloud storage are not in the server's backup. Turn on the storage's own versioning or
  backup if the church wants a copy.


## The member app (part 11, paid extra)

- **Https and the right address.** `APP_URL` must be the address members use (for example
  `https://grace.example.org`): passkeys work only over https and only for that address, and the sign-in links in
  e-mails point to it.
- **SMS set up** (Messages → Settings) for sign-in codes by SMS. Without it members sign in with a link by e-mail or
  their password; the app says so.
- **The server's e-mail** (`MAIL_*`) for sign-in links.
- **Members open `https://<the church's address>/my/`** and can add it to their home screen (on an iPhone this is
  also what lets it show notifications: Share, then Add to Home Screen).
- **A cache that every web worker shares** (the default database or file cache is fine; not `array`): a sign-in link
  is kept there for 15 minutes.
- **Giving in the app** needs the giving extra and online giving set up and open (Giving → Online payments), as for
  the public giving page. The provider sends members back to `/my/payment`, so `APP_URL` must be right here too.
- **Sermons and the live service in the app** need the media extra. Members see the church's published sermons and
  live services even when the public watch pages are shut. A recording on the church's own media server plays from
  Zoe, as on the public pages.
