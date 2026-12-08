# Part 1a state (2026-12-08)

- `server/`: Laravel 13. Church (`churches`) and structure (`church_units`), `system_meta`, `licenses`; the platform's
  audit and outbox tables come from its migration.
- `App\Domain\Church\ChurchStructure`: install, add, rename, close, reopen. `App\Domain\Licensing\Licence`: status,
  activate, hasExtra, assertWithin, installation code. Commands: `ecclesia:install`, `licence:status`,
  `licence:activate`.
- Tests: `tests/Feature/ChurchStructureTest.php`, `LicenceTest.php` (10). Helpers in `tests/Pest.php` sign keys with
  a per-run development key.
- Depends on ZionEX Platform 0.2.0 (audit, outbox, recorder, machine fingerprint). Locally through a path
  repository to `../zionex-platform`; switched to the Git repo with `^0.2` once 0.2.0 is tagged.
- Waiting on the owner: PostgreSQL role and databases `ecclesia` / `ecclesia_test`; secret `PLATFORM_READ_TOKEN` in
  this repo for CI; platform tags.
- Next: 1b staff, sign-in and roles (move the Suite's sign-in and passkeys into the platform first).
