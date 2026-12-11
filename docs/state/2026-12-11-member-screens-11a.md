# Member app screens and the office's approvals page (11a, third PR), 2026-12-11

Built (branch member-screens-11a); part 11a is complete.
- **Member app at /my/** (web/my.html + web/src/my/, a second Vite page built with the back office into
  public/app-build): sign-in (code by SMS, link by e-mail, password, passkey; family choice), Home, My details
  (own details, household, children; ask for a change, withdraw, last decision), Settings (notifications, password,
  passkeys, sign out). Bottom menu and top bar sit outside the scrolling area (flush; measured at 375x812).
- **Served by Laravel** (MemberAppPageController): /my/{path} → my.html, /my/manifest.webmanifest (the church's name,
  scope /my/, so it installs as the church's app), /my/sw.js (web/public/my-sw.js: shows notifications, opens their
  page; nothing offline yet). /my-api/info: church name, logo, whether SMS is set up (shut unless licensed).
- **Office:** "Changes from the app" (/member-changes, People → Members; members.manage and the member_app
  licence) with approve and decline (reason the member sees); home-page reminder with the count.
- Address base: the member app sets the office-ui base to /my (src/my/nav.ts) and never imports src/router.ts; the
  office's page imports only src/my/fields.ts. Tests for the two apps live in separate files for the same reason.
- Tests: server MemberAppPagesTest (4); web MemberApp.test.tsx (5), MemberChanges.test.tsx (1). Dialog tests focus a
  field first (Fluent hides an unfocused modal from the accessibility tree in jsdom).
- Seen in the browser with sample answers (temporary page, deleted) in dark and light at phone size, and on the
  real server: /my/ loads, the worker registers for /my/ only, the unlicensed dev install shows "not turned on".

Next: 11b giving (MoMo, card) and events with tickets in the member app.
