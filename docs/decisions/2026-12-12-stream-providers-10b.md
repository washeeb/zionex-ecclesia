# Zoe sets live streams up with the provider, part 10b (2026-12-12)

## Found
In 10a the church set each stream up at the provider and pasted the link. The owner asked for Zoe to do it.

## Decided, and why
- **One provider per church**, chosen in Live services › Stream provider. Only someone with church-wide media rights
  can change it. Pasting a link still works for every live service, whatever the provider.
- **Keys** are kept like the payment and SMS keys: encrypted, never shown back, and kept out of the audit trail and the
  outbox. An empty box keeps the saved key, and choosing another provider starts afresh. IDs that are not secret (the
  Cloudflare account ID, Mux token ID, Google client ID) are shown back so they can be checked.
- **Cloudflare Stream:** one live input per live service, recorded automatically. The player plays the live input,
  which shows the broadcast while live. The recording is the input's first ready video. The church's Cloudflare
  address is read from the playback address in the reply.
- **Mux:** a live stream with public playback, and each broadcast kept as a public asset. End tells Mux the stream is
  complete. The recording is the newest asset's public playback id.
- **YouTube:** the church's own channel, connected once with Google's sign-in, asking for offline access to the
  `youtube` scope. Zoe keeps the refresh token, encrypted, and gets a short-lived access token for each call. The
  church makes its own OAuth client in Google Cloud and enters its ID and secret. A shared SyncLytics client would
  need Google's app verification, and would put every church's channel behind one SyncLytics account.
  - Each live service gets a broadcast bound to its own stream. The broadcast starts and stops itself when the video
    arrives and stops, with no test step.
  - Broadcasts are public or unlisted, as the church chooses.
  - End asks YouTube to complete the broadcast. "Already over" counts as done.
  - The recording is the broadcast's own video.
  - The `state` value in the sign-in round trip is tied to the person's session.
  - A new client ID or secret means connecting again.
- **Set up before anything is saved.** When the provider refuses, nothing is saved here, and the message says what
  the provider said. If saving fails after the provider has made the stream, it stays at the provider unused.
- **Ending still ends here when the provider cannot be reached.** What the provider said is kept on the live service
  and shown in the list. Going live, by contrast, stops if the provider refuses.
- **Server and key** are shown only to someone who runs media at that place. The key is hidden until "Show the key"
  is pressed. It is stored encrypted and kept out of the audit trail.

## To confirm with real accounts
The calls follow each provider's documentation, and the tests fake the providers' answers. Two things are not stated
in YouTube's reference and should be confirmed on a real channel: that the broadcast's id is the video's id (watch
and embed), and that "already over" comes back as `redundantTransition` or `invalidTransition`. Before a church relies
on any provider, run one test service with real keys: schedule, stream from OBS, go live, end, keep as a sermon.
