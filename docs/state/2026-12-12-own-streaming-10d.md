# State: part 10d, own media server and live cast, 2026-12-12

Branch `own-streaming-10d`, from `podcast-10c` (PR 25):
- Migration `2026_12_27_100001_add_own_streaming_and_live_cast`:
  - `media_settings.listen_url`, `listen_type`;
  - `live_streams.live_cast`;
  - `sermons.recording_path`, `recording_bytes`, `recording_note`.
- Disk `media` (storage/app/media).
- `Providers\OwnServer`: create, `secretOf`, `recording`, `check` (control API), `download` (playback `/list` + `/get`).
- `MediaSetting::KEYS['own']` (four addresses; the playback and control addresses are filled in as 127.0.0.1:9996 and
  :9997), plus a `token` Zoe makes; `ownPlayer()`.
- `Media`: own provider; `live_cast` on schedule; `keepOwnRecording`, `fetchAgain`, `fetchRecording` (after the
  response); listen address in the public pages settings.
- `OwnMediaController::auth` (`POST /media/own/auth`, no CSRF, no throttle).
- `WatchController`: own player, `/sermons/{id}/video.mp4`, `/listen`.
- `PodcastFeedController`: `podcast:liveItem`; "Live now" on the podcast page.
- API: `GET api/sermons/{id}/video.mp4`, `POST api/sermons/{id}/fetch-recording`; `own_config` and `own_defaults` in
  the media options.
- Web (Media.tsx):
  - the provider dialog offers the own server and shows the mediamtx.yml lines;
  - the live audio fields are in the public pages settings;
  - a live cast tick box on each live service;
  - fetched recordings play, with "Fetch it again" when fetching failed.
- Tests: `OwnStreamingTest` (4), and 3 new tests in `Media.test.tsx`.
- Browser check on a temporary church, then wiped:
  - the provider dialog filled in the usual addresses and gave the lines after saving;
  - the message when the server cannot be reached is plain;
  - the live audio setting saves;
  - a live cast was scheduled and went live;
  - the hook answered 200 for the right key and 401 for a wrong one;
  - the watch page embedded the player, and `/listen` showed "Live now".
- `docs/install-requirements.md` has the 10d sections.

Next: a real MediaMTX run (needs the owner's OK to download it); S3 storage (owner's OK for the package); part 11,
the member app.
