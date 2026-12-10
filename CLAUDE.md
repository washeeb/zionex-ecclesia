# Agent rules (short)

- Plan: `docs/PLAN.md` (owner decisions). Resume from the newest notes in `docs/state/`; reasons in `docs/decisions/`.
- Layout: `server/` Laravel 13 (JSON API under `/api`, sign-in under `/auth`) · `web/` the staff back office (React +
  TS + Vite + Fluent v9). `npm run build` in `web/` writes to `server/public/app-build` (not in git); Laravel serves it
  at `/app/…`. `npm run dev` (port 5180) proxies `/api` and `/auth` to 8020. The member app comes in a later part.
- Look: the ZionEX back office in Zoe's variation, from `@washeeb/zionex-office-ui` + `@washeeb/zionex-tokens`
  (GitHub Packages; `web/.npmrc` reads `NODE_AUTH_TOKEN`, locally `$env:NODE_AUTH_TOKEN = gh auth token`). Colours
  (wine #9F1239, gold #C9A227, navy #031E4C) and the cross mark come from the tokens: no hex colours in `web/src`.
  Change the look in the Platform, not here.
- Shared code lives in ZionEX Platform (`../zionex-platform`, Composer `synclytics/zionex-platform`): licensing,
  audit trail, outbox, recorder, sign-in, the office look. Code the Suite has moves there when Zoe needs it; never copy it into this repo.
- Invariants: UUIDv7 ids; money = integer minor units + currency; posted records immutable (reverse, never edit);
  every change = domain service + the platform Recorder (one transaction, audit row, outbox event). Index every
  foreign key.
- Deny by default; missing scope ≠ global scope. Pastoral notes and prayer requests: need-to-know, reads audited.
- Personal data (members, households, consent notes, follow-up outcomes) is listed in the model's `auditRedacted()`,
  so it never reaches the audit trail; erasing a person (`Members::erase`) also blanks their outbox snapshots and bell
  messages. A new personal field goes in both places. Card codes, pick-up codes and photo paths stay out of the audit
  trail too; photos are only kept with consent and are served privately.
- Church data includes religious belief (Act 843 special category): consent, export and erase on request, masked
  names before any cloud AI.
- Paid extras (owner 2026-12-08): giving and finance, projects and tasks, inventory, live stream and podcast, member
  app. They open only when the licence names them (`Licence::hasExtra`).
- Tests: `cd server && php artisan test` (Pest, PostgreSQL `zoe_test`) · `cd web && npm test` (Vitest) and
  `npm run typecheck`. Dev server port 8020.
- Never commit secrets (`.env`, audit key, signing keys). End of task: a note in `docs/state/` and, for a decision,
  `docs/decisions/` (new files, dated).
