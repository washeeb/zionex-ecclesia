# State: forgery exemptions fixed; real MediaMTX partly tested, 2026-12-12

Branch `fix-forgery-exemptions`:
- `routes/web.php`: payment notices, the e-mail unsubscribe POST and the media server's checks exempt
  `PreventRequestForgery` (they exempted `ValidateCsrfToken`, which did nothing: every call got 419).
- `ForgeryExemptionsTest` (3): the check is on, as in production.
- `mediamtx.yml` lines: `rtsp: no`, `webrtc: no`, `srt: no`, `moq: no`. The embedded player address ends with `/`.
- `docs/install-requirements.md`: the ports and how to apply the lines.

MediaMTX v1.22.1 was run on 127.0.0.1 only, from the scratchpad, and stopped afterwards. Next: a stream sent with
ffmpeg or OBS (needs the owner's OK to download), to prove publishing, the player and fetching the recording.
