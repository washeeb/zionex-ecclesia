# 2026-12-12 — Installers: Ubuntu script and Docker (part 12b-2)

Built on 12b-1 (backups). Next: 12b-3, the Windows PC installer and the Windows offline pack; then 12c, the
installation guide PDF.

- `installer/ubuntu/install.sh`: first install and updates with one command (`--zip`, `--domain`, `--email`,
  `--no-domain`, `--instance`, `--skip-backup`, `--ci`). Modelled on the Suite's script, without Reverb or queue
  workers (Zoe has none). Updates pause the cron file and run `zoe:backup --by="Before the update"` first.
- `installer/docker`: one image from a release (vendor and screens must be in it), nginx + PHP-FPM + `schedule:work`
  under supervisord, PostgreSQL 17 client tools for backups, Caddy behind `--profile https`, `TRUSTED_PROXIES` read in
  `bootstrap/app.php` (only when set). `Dockerfile.dockerignore` keeps `.env`, storage and logs out.
- `release:build` now puts `installer/` beside `server/` in the ZIP.
- CI `packaging.yml` (on PRs touching the installers): Ubuntu install, update (backup made, APP_KEY kept, restore
  drill), a second church on the same server kept apart; Docker with Caddy, only 127.0.0.1 reachable, every image
  layer checked for `.env`, backups and logs, a backup and its check inside the container.
- `.gitattributes`: Linux line endings for the installer files on Windows checkouts too.
