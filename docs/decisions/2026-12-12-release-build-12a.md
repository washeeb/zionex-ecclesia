# Release build and licence check-in, 2026-12-12

- **Same mechanism as the Suite** (owner 2026-12-12: "signed release ZIP, as the Suite"): one signing key for every
  product, a hidden stamp per church, a signed manifest of the files that enforce the licence, the libraries in the
  ZIP so installs need no access to private repositories.
- **The public key moved into config/zoe.php.** It is not secret, and in .env anyone could add their own key; in the
  config it is one of the guarded files.
- **The version lives in the signed manifest**, so it cannot be edited to silence the update notice, and a repository
  copy is plainly "dev" (never told to update).
- **Update notice through the existing check-in** (owner: "also an in-app update available notice"): no new server
  or endpoint, the answer is already signed, and older Suites ignore the extra field. Only licence managers see it.
- **Builds are logged beside the ZIPs** (`dist/builds.jsonl`) instead of a database: Zoe is built on SyncLytics' PC,
  which has no vendor database for Zoe.
- **The screens come from the working folder** (they need npm and the private packages); the build warns when
  server/ or web/ has uncommitted changes.
