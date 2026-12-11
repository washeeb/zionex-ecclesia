# Member app profile, family, change approvals and push (11a, second PR), 2026-12-11

Built (branch member-profile-11a), server side:
- Tables `member_changes` (encrypted field => new value; pending | approved | declined | withdrawn; who decided,
  when, why), `push_subscriptions` (member phones) and `web_push_keys` (one key pair per church, private key
  encrypted with the app key).
- Member side (`/my-api`, signed in): `profile` (own details, household first names and places, the children a head
  or spouse looks after, any request waiting, the last decision), `profile/changes` (ask; a newer request for the same
  person replaces one waiting), `profile/changes/{id}` DELETE (withdraw), `push/key`, `push/subscriptions` (POST,
  DELETE).
- Office (`/api`, members.manage at the member's assembly): `member-changes`, `member-changes/{id}/approve` (applies
  through `Members::update`, so the same checks and audit), `member-changes/{id}/decline` (reason required, the
  member sees it). The member gets a notification either way.
- Member-changeable fields: MemberProfile::FIELDS (no care notes, journey, invited by or first visit).
- MemberPush: as the Suite's PhonePush (keys made with resources/openssl/openssl.cnf for Windows PHP), but on
  minishlink/web-push 11 (Zoe's Guzzle 8; web-push 9 needs Guzzle 7). Proved by a real send to a local receiver:
  aes128gcm body, VAPID header, delivered one marked sent, a 410 one removed.
- Members::clean() checks details without saving (used before the office applies them).
- Member-app test helpers moved to tests/Pest.php; tests/Feature/MemberProfileTest.php (8).

Next: 11a-3 the member app screens (/my: sign-in, profile, family, notifications, service worker) and the office's
approvals screen.
