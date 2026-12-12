# Release build and licence check-in (12a-1), 2026-12-12

Built (branch release-build-12a):
- `php artisan release:build --customer="<church>" --release=1.0.0 --key=<signing key file>` (SyncLytics' PC only):
  git archive of HEAD:server (no tests, no phpunit.xml), hidden stamp in every app/ PHP file (`Watermark`), signed
  `bootstrap/release-manifest.json` (build, version, product, customer, commit, kid, hashes of
  `ReleaseManifest::PROTECTED`), the screens (`npm run build` in web/ → public/app-build), the PHP libraries
  (`composer install --no-dev`). ZIP `dist/zionex-zoe-<version>-<church>-<build>.zip`; `dist/builds.jsonl` keeps which
  build went to whom (`/dist` ignored by git). Refuses the dev key and a key file that is not the listed public key.
- SyncLytics' public key `syn-2026-1` now sits in `config/zoe.php` (not .env), so the manifest guards it.
- `ReleaseManifest::check()`: a release whose guarded files changed, or whose manifest is not signed with a
  production key, is view only (`Licence::compute`). `ReleaseManifest::version()` is "dev" for a repository copy.
- `licence:checkin` (daily 03:15): report as the Suite's plus `product` and `version`; verifies the signed answer
  (nonce, licence id, production or dev key); keeps status/message/revoked; enters a renewed key; keeps
  `answer.latest` (version, released_on, notes) in system_meta `latest_release`. `CheckIn::update()` shows it when
  newer than this copy: Licence page notice and a portal reminder for licence managers.
- Licence page: version and build, last check-in. Installation code names the build.
- `zoe:trace <file>` reads the stamp.
- Proved: a full build with a throwaway key (never the real one) in the scratchpad: 20 MB ZIP with screens and
  libraries, no tests/.env/dev tools; the built copy's own check passed, and failed after routes/web.php changed.
  Deleted afterwards.
- Tests: ReleaseTest (3).

Next (12a-2): the Suite's licence server adds `latest` per product to the check-in answer; SES Licensing gets Zoe's
paid extras and plans, and a place to publish a release (version, date, notes) that its sync sends to the server.
