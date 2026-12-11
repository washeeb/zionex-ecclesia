# Calls from other servers were refused (419); found testing a real MediaMTX (2026-12-12)

## Found
- On the first run of a real MediaMTX (v1.22.1, official build, checksum checked), Zoe refused every one of the
  media server's checks with **419 "Page Expired"**. That is Laravel's protection against forged form posts.
- **Three routes were affected**, all meant to be called from outside Zoe:
  - payment notices from Hubtel, Paystack, Flutterwave and custom gateways (`payments/notice/{provider}`, part 7c);
  - the one-click unsubscribe from e-mails (`POST m/stop/{recipient}`, part 6a);
  - the media server's checks (`media/own/auth`, part 10d).
  On a running server, a payment notice was refused with 419 in the same way. So on every install, online payments
  were never confirmed by the provider's notice.
- **Cause:** the routes exempted `ValidateCsrfToken`. In Laravel 13 that is only a subclass; the web group runs
  `PreventRequestForgery`. Exempting a subclass exempts nothing.
- **Why nothing caught it:**
  - Laravel turns the check off in tests.
  - The 10d browser check called the hook from Zoe's own page, which the check lets through because it is the same
    site.
  - Payment notices had only been tested in Pest.

## Decided
- The three routes exempt `PreventRequestForgery`, the class the web group runs. Each still has its own guard:
  - payment notices are checked by the provider's signature;
  - the unsubscribe link is signed;
  - the media server's checks rest on the stream key and Zoe's token.
- `ForgeryExemptionsTest` turns the check back on, as it runs in production. It shows the three routes answer, and
  that an ordinary form post is still refused with 419. Against the old routes it fails with 419.
- Zoe's lines for `mediamtx.yml` now turn off the servers Zoe does not use (RTSP, WebRTC, SRT and MoQ). MoQ is new
  in 1.22 and listens on every network interface. The line was proved on the real program, which closed MoQ when
  its config reloaded.
- The player address Zoe embeds now ends with `/`, because MediaMTX redirects the address without it.

## Seen on the real MediaMTX
- Zoe's "check" answered through the hook with Zoe's token: "0 streams coming in now".
- A viewer opening the player for a scheduled stream was let in (200). One for an unknown path was refused (401)
  with a `Basic` challenge, so a browser would show a sign-in box. Zoe only embeds the player while a service is
  live and the pages are open, so ordinary viewers do not meet it.
- Zoe's dev server (`php artisan serve`) handles one request at a time. A check started from the browser waits on
  itself (Zoe calls MediaMTX, which calls Zoe), so on the dev server Zoe's calls were started from the command line.
  PHP-FPM in production runs many workers.
- **Not yet run:** publishing a stream, the player playing it, and fetching the recording. They need a program to
  send a test stream (ffmpeg or OBS). None is on this machine, and downloading one needs the owner's OK.
