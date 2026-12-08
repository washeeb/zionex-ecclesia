# Part 1a state (2026-12-08)

- `server/`: Laravel 13. Church (`churches`) and structure (`church_units`), `system_meta`, `licenses`; the platform's
  audit and outbox tables come from its migration.
- `App\Domain\Church\ChurchStructure`: install, add, rename, close, reopen. `App\Domain\Licensing\Licence`: status,
  activate, hasExtra, assertWithin, installation code. Commands: `ecclesia:install`, `licence:status`,
  `licence:activate`.
- Tests: `tests/Feature/ChurchStructureTest.php`, `LicenceTest.php` (10). Helpers in `tests/Pest.php` sign keys with
  a per-run development key.
- Depends on ZionEX Platform 0.2.0 (audit, outbox, recorder, machine fingerprint). Installed from the platform's
  Git repo with `^0.2` (Composer needs a GitHub token that can read it).
- CI needs the repository secret `PLATFORM_READ_TOKEN` (read access to zionex-platform).
- Next: 1b staff, sign-in and roles (move the Suite's sign-in and passkeys into the platform first).
