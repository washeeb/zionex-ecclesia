# Member app sign-in (11a, first PR), 2026-12-11

Built (branch member-sign-in-11a): the server side of members signing in, apart from staff.
- Tables `member_accounts` (one per member, made at the first sign-in; holds no personal details) and
  `member_passkeys` (members' passkeys, never in staff's `passkeys` table). Guard `member`, provider
  `member_accounts`.
- `/my-api/*` (JSON, session cookie), closed unless the licence names `member_app` (MemberAppOpen, which also
  signs out a member whose record has been closed, read fresh each request).
- Ways in: `auth/send` (a code by SMS to a phone, or a link by e-mail; the same answer whether or not the record
  exists; 3 per 10 minutes per phone or address), `auth/code` (5 tries), `auth/link` (once, 15 minutes),
  `auth/choose` (a family sharing a phone or address picks among those records only), `auth/password`,
  `auth/passkey/options` + `auth/passkey` (FindMemberPasskey looks only in member_passkeys).
- Signed in: `auth/me`, `auth/sign-out`, `account/password` (first one within 15 minutes of signing in, later ones
  need the current one; 12+ characters, mixed), `account/passkeys` (list, options, add, remove).
- Audit rows name the member by number ("Member GCI-M00001"), never by name.
- Tests: tests/Feature/MemberSignInTest.php (9). `nextRequest()` in it resets the guards between requests, as a real
  server does (Laravel keeps `auth:member`'s guard choice in one process).

Next: 11a-2 profile, family and change requests with office approval, and push notifications; then 11a-3 the member
app screens (/my) and the office's approvals screen.
- Tests: the suite runs with 512M (phpunit.xml); the podcast test's large fake upload passed PHP's 128M default once the suite grew.
