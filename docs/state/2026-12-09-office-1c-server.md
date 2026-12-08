# Part 1c, server side (2026-12-09)

- JSON API under `/api` (session, signed in, second step set up, own password chosen), one controller per screen in
  `app/Http/Controllers/Api`: church details and logo, set-up wizard (`/api/setup`, finish, test e-mail), licence,
  structure (`/api/units`), departments and groups, staff (add, give and take roles, close, reopen, sign-in method,
  temporary password, clear second step), roles (with the permission list), audit trail (filters, verify), the
  person's access (for the menu), password, and the bell (`/api/notifications`).
- Public: `/api/public` (church name, logo flag) and `/api/church/logo` for the sign-in page.
- `App\Domain\Church\ChurchDetails` (details, logo, levels used, finish set-up). Churches gain contact details, logo,
  `uses_areas`, `uses_districts`, `setup_completed_at`; users gain `must_change_password`; `notifications` table.
- New permission `church.manage`. `config('ecclesia.built_part')` (1) limits the permissions the role editor offers.
- Broken rules answer 422 with the message; a missing or read-only licence answers 423 with the reason.
- Tests: `BackOfficeApiTest.php` (13) and an appointment-chain test; 45 in all.
- Next: the screens (React + TS + Vite + Fluent v9 in `web/`), Ecclesia's colours (wine #9F1239, gold #C9A227, on
  the ZionEX navy).
