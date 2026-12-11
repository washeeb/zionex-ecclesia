# Own media server and the live cast, part 10d (2026-12-12)

## Decided, and why
- **The church's own media server is MediaMTX.** PHP cannot take an RTMP stream, so something must sit beside Zoe.
  MediaMTX is a single MIT-licensed program for Linux, Windows and macOS. It takes RTMP, gives each stream a player
  page, records, and asks an HTTP address who may publish or watch. That last part lets Zoe stay in charge without
  holding the video. Its documentation (v1.22.1) was read for each detail used here: the auth body fields and actions,
  RTMP credentials in the address's query, `/list` and `/get` on the playback server, and `/v3/paths/list` on the
  control API.
- **It is a fourth provider, beside YouTube, Cloudflare Stream and Mux.** It uses the same screens: Zoe makes the
  stream, gives the server and key, and keeps the recording.
  - Each stream gets a random path (`live/<16 characters>`) and a 128-bit secret in the key
    (`<name>?user=zoe&pass=<secret>`, the form OBS sends).
  - Zoe's hook (`POST /media/own/auth`) allows publishing only with that secret, while the live service is coming up
    or live.
  - Viewers are allowed only while the public pages are open.
  - Recordings and the control API are open only to user "zoe" with a token Zoe makes and keeps encrypted. Staff never
    type or see it.
  - The hook has no per-address limit, because every viewer's check comes from the media server's own address.
- **Zoe writes the lines for `mediamtx.yml`**, so nobody has to work out the hook address and settings.
- **The player is MediaMTX's own page, embedded** (its documentation shows the iframe). Zoe ships no video player
  library, so nothing new is downloaded. Browsers refuse an http player inside an https page, so the player address
  must be https (http only for localhost).
- **Recordings are copied into Zoe.** Zoe takes the whole span, from the first part to the end of the last, with
  gaps included, as one MP4 from the playback server. It is served by Zoe with byte ranges, so seeking works, and the
  media server can delete its own copy after 30 days.
  - The copying runs after the page has answered, as messages are sent, because Zoe has no queue worker.
  - A failure leaves a plain note on the sermon and a "Fetch it again" button.
- **The live cast is plain audio from an Icecast or Shoutcast address.** It works in every browser and phone without
  a player library, on little data, and with the software churches already use (BUTT, OBS, mixers).
  - It appears on `/listen`, on the watch page ("Listen only"), on the podcast page ("Live now"), and in the podcast
    feed as a Podcasting 2.0 `podcast:liveItem` (pending, live or ended). Apps that know live items show it; others
    ignore it.
  - Zoe never holds the Icecast source password.
- **MediaMTX for audio-only was not used.** Its documentation does not say it can serve audio-only HLS, and its player
  is a video page.

## Not proven yet
- Zoe's side is tested with the media server faked from its documentation. It was also checked in the browser
  against the running dev server: the key-check hook answered correctly without cookies, and the watch page embedded
  the player address.
- A real MediaMTX was **not** run: it is a download that needs the owner's OK. That run should confirm three things:
  publishing with the key from OBS, the player playing inside the watch page, and `/get` returning one MP4 that plays
  and seeks.
