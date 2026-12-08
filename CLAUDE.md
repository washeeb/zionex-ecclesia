# Agent rules (short)

- Plan: `docs/PLAN.md` (owner decisions). Resume from the newest notes in `docs/state/`; reasons in `docs/decisions/`.
- Layout: `server/` Laravel 13 (API, staff back office server side). The staff app and the member app (React + TS +
  Vite + Fluent v9) come in later parts.
- Shared code lives in ZionEX Platform (`../zionex-platform`, Composer `synclytics/zionex-platform`): licensing,
  audit trail, outbox, recorder. Code the Suite has moves there when Ecclesia needs it; never copy it into this repo.
- Invariants: UUIDv7 ids; money = integer minor units + currency; posted records immutable (reverse, never edit);
  every change = domain service + the platform Recorder (one transaction, audit row, outbox event). Index every
  foreign key.
- Deny by default; missing scope ≠ global scope. Pastoral notes and prayer requests: need-to-know, reads audited.
- Church data includes religious belief (Act 843 special category): consent, export and erase on request, masked
  names before any cloud AI.
- Paid extras (owner 2026-12-08): giving and finance, projects and tasks, inventory, live stream and podcast, member
  app. They open only when the licence names them (`Licence::hasExtra`).
- Tests: `cd server && php artisan test` (Pest, PostgreSQL `ecclesia_test`). Dev server port 8020.
- Never commit secrets (`.env`, audit key, signing keys). End of task: a note in `docs/state/` and, for a decision,
  `docs/decisions/` (new files, dated).
