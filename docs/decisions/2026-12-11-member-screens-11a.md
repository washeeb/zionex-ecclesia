# Member app screens, 2026-12-11

- **A separate page at /my/, not part of /app/.** The member app installs as the church's own app (its manifest
  carries the church's name and is scoped to /my/), its service worker cannot touch the back office, and members
  never download the office's screens' code paths for staff. Built in the same Vite build so there is one web
  folder and one release step.
- **Bottom menu with three places** (Home, My details, Settings) for one-hand use on a phone; giving, events, prayer
  and sermons join it in 11b and 11c.
- **The change form sends only what differs**, and opens with any waiting request filled in, so a member can correct
  it; the server replaces the waiting one.
- **No offline pages yet:** the worker only shows notifications. Keeping pages offline waits until there is content
  worth reading offline (sermons, 11c).
