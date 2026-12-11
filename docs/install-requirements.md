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
