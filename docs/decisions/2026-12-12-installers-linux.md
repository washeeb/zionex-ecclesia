# 2026-12-12 — Installers: Ubuntu script and Docker

**Found:** the Suite's installers are the proven model, but they carry Reverb, a queue worker and the till app,
which Zoe does not have. The release ZIP held only `server/`, so the installers were not in what churches receive.
CI found that two backups in the same second collided on the file name (fixed in the backups PR).

**Decided:**
- Copy the Suite's install script's structure (same steps, same retries for busy package sources, same shared-server
  layout), not a shared script: the two products' steps differ, and a shell script is not something the platform
  package can hold.
- An update always makes a backup first and stops before changing anything if it fails; `--skip-backup` exists for a
  server whose backups are broken and were taken by hand.
- Docker publishes Zoe on 127.0.0.1 only, with Caddy as the way in: Zoe then trusts the proxy's https headers
  (`TRUSTED_PROXIES=*`) safely, because nothing else can reach it. Outside Docker no proxy is trusted unless set.
- The Docker image is built from a release (vendor and screens in it), not from source: what runs is what was signed.
- Caddy's `email` line is written only when ACME_EMAIL is set (an empty one stops Caddy).
- The container has no machine id, so the licence follows the database cluster, which lives in a volume and survives
  image updates.

**Why:** the owner chose all four install routes with signed release ZIPs (2026-12-12); these two are tested end to
end in CI because this PC has no Docker or Linux.
