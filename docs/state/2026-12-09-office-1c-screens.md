# Part 1c, screens (2026-12-09)

- `web/`: the staff back office in React 19 + TypeScript + Vite + Fluent UI v9, in Ecclesia's colours (wine
  #9F1239, gold #C9A227, on the ZionEX navy #031E4C), light and dark following the computer's setting.
- Screens: sign-in (password, then the second step or a passkey), forced second-step set-up and forced password
  change, the shell (navy top bar, bell, account menu, menu filtered by the person's permissions, licence banner),
  Home, Set-up wizard (licence, church details, structure, departments, role titles, your second step, test e-mail),
  Church details and logo, Structure, Departments & groups, Staff, Roles (custom roles), Licence, Audit trail
  (filters, show older, check nothing was altered), My account (password, second step, passkeys).
- Build: `cd web && npm run build` writes `server/public/app-build` (not in git); Laravel answers `/app/{any page}`
  with its `index.html`, and `/` goes to `/app/`. Dev: `npm run dev` on 5180, proxying to 8020.
- Tests: `web/src/*.test.ts(x)` (6: code rules, API helper, sign-in flow, menu by permission, licence banner, forced
  password change); a server test for the `/app` route (46 in all). CI gains a `web` job (typecheck, test, build,
  audit).
- Checked in the browser on 8020 at desktop and phone width, dark and light; the dev database was emptied after.
- Next: part 2 (members) per `docs/PLAN.md`.
