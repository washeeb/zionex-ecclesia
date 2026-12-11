# What a Zoe server needs (for the installation guide, part 12)

Each part adds what it needs from the server here, so the part 12 installation guide and installer are built from
this list and nothing is lost on the way. Each line says what to set and why.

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

## Self-hosted streaming (part 10d)

Added by part 10d.
