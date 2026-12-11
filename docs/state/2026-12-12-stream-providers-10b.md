# State: part 10b, Zoe sets streams up with the provider, 2026-12-12

Branch `stream-providers`:
- Migration `2026_12_25_100001_add_stream_provider_links`:
  - `media_settings` gets `stream_provider`, `credentials` (encrypted) and `youtube_privacy`;
  - `live_streams` gets `made_by_zoe`, `provider_stream_id`, `ingest_url`, `stream_key` (encrypted) and
    `provider_note`.
- `App\Domain\Media\Providers`: `StreamProvider`, `Cloudflare`, `Mux`, `YouTube`, `MadeStream`.
- `Media`:
  - `saveStreamSettings`, `provider`, `checkProvider`;
  - `youtubeConnectUrl` and `youtubeConnected`;
  - `schedule` takes `make`; `setStatus` tells the provider; `keepAsSermon` asks the provider for the recording.
- API routes:
  - `PUT /api/media/stream-settings` and `POST /api/media/stream-settings/check`;
  - `POST /api/media/youtube/connect` and `GET /api/media/youtube/callback` (the redirect address Google is given);
  - `GET /api/live/{id}/key`.
- Web: in Live services, a "Stream provider…" dialog, "Zoe sets the stream up on …" when scheduling, and "Server and
  key".
- Tests: `StreamProvidersTest` (5, providers faked), `Media.test.tsx` (8).
- Checked in the browser on a temporary church, then wiped: the provider dialog and the YouTube set-up text, and the
  refusal when connecting without keys. No call was made to any provider.

Next: 10c, the podcast and self-hosted streaming.
