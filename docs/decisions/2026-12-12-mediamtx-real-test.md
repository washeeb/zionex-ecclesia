# The church's own media server, tested end to end on a real MediaMTX (2026-12-12)

## How it was tested
- MediaMTX v1.22.1 (official Windows build) and ffmpeg 9.1 (BtbN build) were each checked against their published
  checksums, with the owner's OK to download them.
- MediaMTX was set up only with the lines Zoe gives for `mediamtx.yml` (plus 127.0.0.1 addresses for the test), on a
  temporary test church that was wiped afterwards.
- ffmpeg sent a 90-second test stream (H.264 and AAC over RTMP), with the server and key Zoe gave, combined the way
  OBS does.

## What happened
- **A wrong key was refused:** Zoe answered 401 and MediaMTX closed the connection.
- **The right key streamed:** MediaMTX recorded both tracks, and Zoe's check said "1 stream coming in now".
- **It played in the church's watch page:** MediaMTX's player was embedded in `/watch` and played the live picture
  in the browser.
- **The recording came back whole:** keeping the ended service as a sermon fetched one MP4 from the playback server
  in under a second (MediaMTX on the same machine). It was 8.9 MB, 89.98 seconds, 640×360 H.264 with AAC audio
  (checked with ffprobe).
- **It plays and seeks from Zoe:** the public sermon page played it, and jumping to 60 seconds worked, through Zoe's
  byte-range serving.
- **After the service ended,** the same key was refused (401), and so was the player (401).

## Decided
- Nothing in Zoe needed changing beyond what PR 28 fixed. That was the forgery exemption, found in the first part of
  this test.
- MediaMTX discards an audio sample that arrives too late at the start of a stream ("sample of track 2 received too
  late"). It is a warning only; the recording had both tracks for its full length.
