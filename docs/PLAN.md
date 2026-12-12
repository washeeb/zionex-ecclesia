# ZionEX Zoe — plan (2026-12-08)

Church management for a single church or a whole denomination, with its own live stream and podcast. Step 4 of the
ZionEX product-line plan (Suite repo `docs/decisions/2026-12-06-zionex-product-line.md`).

## Owner decisions (2026-12-08)

- **Denomination-ready.** One installation per church or denomination, cloud or on-premises, as with the Suite.
  Head office → areas → districts → assemblies; a single church is one assembly. Head office sees everything, an
  assembly sees its own.
- **Live stream:** through a stream provider by default (YouTube Live, Cloudflare Stream or Mux), shown in the
  church's own branded player. **Self-hosted streaming is an option** (RTMP in, HLS out) for churches with the server
  and upload bandwidth for it.
- **Podcast:** hosted by Zoe itself by default (audio files kept on the church's server or its own storage,
  served with the RSS feed), or through a podcast host. Added by the owner 2026-12-08.
- **Members** get an installable web app (PWA). Phone-store apps come later.
- **Scope** of the first release (owner's list, "include but don't limit to"): members and attendance; giving and
  finance; groups, events and messages; live stream and podcast; targeted communication (email, bulk SMS,
  announcements, push, to chosen segments rather than everyone); projects and tasks; inventory; events and
  registration (sign-ups, RSVPs, tickets, service and ministry planning); pastoral care and prayer requests (tracked
  discreetly).

## Ground rules (same as the Suite)

- Laravel 13, PostgreSQL, React 19 + TypeScript + Vite, Fluent UI v9. Pest and Vitest.
- UUIDv7 ids; money in integer minor units plus currency; posted records immutable (reverse, never edit); every change
  is a domain service, one transaction, an audit row and an outbox event. Index every foreign key.
- Deny by default; missing scope is not global scope. IT Admin gets no church data by default.
- **Data protection (Act 843):** religious belief is special-category data. Consent records per member, need-to-know
  access (pastoral notes and prayer requests are visible only to the people assigned), export and erase on request,
  names masked before any cloud AI, an audit trail on every read of pastoral records.
- **Shared code:** what the Suite already has (sign-in and passkeys, roles, audit and outbox, notifications, finance,
  inventory, projects, installer and updates) moves into ZionEX Platform when Zoe needs it, one piece per PR, so
  the two apps never hold two copies for long. Licensing is already there (platform 0.1.0, product `zoe`). Counted words ("1 file", "3 files") come from platform 0.5.0+; Zoe is on 0.6.0 (2026-12-11).

## Parts (one PR each, in order)

**Paid or free (owner, 2026-12-08):** parts 1–6 are the base licence. **Parts 7–11 are paid extras**, each its own
licence option: giving and finance, projects and tasks, inventory, live stream and podcast, member app.

1. **Foundation**
   - 1a. App skeleton: Laravel + Postgres, the platform licensing package (product `zoe`), the church hierarchy
     (denomination, areas, districts, assemblies), audit and outbox, CI.
   - 1b. Staff, sign-in (passkeys and two-step) and roles with scopes (head office, area, district, assembly, and
     one department or group there): SyncLytics support, super admin and owner at the top, leadership, office,
     department and group roles, and the church's own roles. Departments and groups as places a role can be held.
     (Owner, 2026-12-08.)
   - 1c. Staff back office shell (Fluent v9), Zoe name and colours, first-run wizard.
2. **Members and attendance:** members, families and households, visitors and first-timers with follow-up, member
   journey (visitor → member → baptised → worker), consent records, services and attendance with check-in (QR and
   by name), children's check-in with pick-up codes.
   - **Owner, 2026-12-10:** two PRs. **2a** members, households, visitors with follow-up, the journey and consent
     (server and screens). **2b** services, attendance, check-in by QR and by name, children's check-in.
   - Journey: Zoe starts every church with six stages (first-timer, visitor, regular attender, member, baptised,
     worker), which it may rename; the church adds its own (confirmed, ordained…).
   - Children's pick-up (2b): printed labels (child and parent tags), the code on screen and by message, and a photo
     check of who may collect the child, "and anything we missed".
   - Built: 2a members (2026-12-10), 2b attendance and children's check-in (2026-12-10). Codes by SMS and WhatsApp
     follow with messaging (part 6).
3. **Pastoral care and prayer requests:** requests from members and staff, assigned carers, follow-ups and visits,
   confidential notes (need-to-know, read audit), prayer chains, answered prayers.
   - Built 2026-12-11. Requests from members themselves come with the member app (part 11).
4. **Groups and ministries:** members of departments, cells and home groups (the departments and groups themselves
   come in 1b); leaders' lists; group attendance.
   - Built 2026-12-11.
5. **Events and registration:** calendar, sign-ups and RSVPs, tickets (free or paid), capacity and waiting lists,
   check-in; service planning (order of service, roles and rotas, songs) and ministry rotas.
   - 5a built 2026-12-11: events, registration, tickets (free or paid; paid recorded at the desk, online payment with
     part 7), capacity, waiting list, check-in.
   - 5b built 2026-12-11: service plans (order of service, who leads each part), song library, ministry rotas
     (teams, days, filling in turn). Reminders to people on rotas come with part 6.
6. **Communication:** segments (by group, assembly, age, journey stage, giving, attendance), announcements, email,
   bulk SMS, WhatsApp, push to the member app; templates, scheduling, delivery reports, opt-outs.
   - 6a built 2026-12-11: SMS through Hubtel, Arkesel, mNotify or Twilio (the church picks one), and e-mail; to
     places, groups, ministries, journey stages, women or men, or chosen people; saved wordings with each person's
     name; now or at a set time; delivery reports from the provider; the stop list and the e-mail stop link.
   - 6b built 2026-12-11: notices (announcements) at a place, shown there and at the places under it, printed or sent
     as a message; rota, event and birthday reminders written by themselves each day; choosing by age and by not being
     seen at services.
   - Still to come: push comes with the member app (part 11). WhatsApp waits for a church with a WhatsApp Business
     account and approved message templates, the same as the check-in codes in part 2.
7. **Giving and finance** (paid extra): tithes, offerings, special seeds, pledges and projects; cash counting and MoMo; receipts and
   annual giving statements; church accounts (income, expenses, budgets, bank), head-office remittances from
   assemblies.
   - 7a built 2026-12-11: funds; gifts recorded by hand (cash, mobile money, cheque, bank, card), each named gift with
     a receipt number; mistakes reversed, never changed; offering counts confirmed by a second person; pledges and
     how far they have come; a member's giving and yearly statement; totals by fund and month. Opens only when the
     licence names "giving".
   - 7b built 2026-12-11: money accounts at each place (cash box, bank, mobile-money wallet) with balances; a cash
     book of income, expenses, giving banked and money moved between accounts, never changed (reversed); expenses
     over the church's limit wait for a second person (a new Finance approver role); budgets against actual; a
     monthly share sent up to the district, area or head office, confirmed by the place above; income and
     expenditure for a place and those under it.
   - 7c built 2026-12-11: giving online and paying event tickets by pay link, through Hubtel, Paystack,
     Flutterwave or the church's own gateway (contract in docs/payment-gateway.md). Nothing is recorded until Zoe
     has asked the provider and the amount matches; then it is recorded once, as a gift (receipt for a named giver)
     or a paid ticket. Waiting payments are asked about again every five minutes; a different amount goes on the
     to-do list.
   - 7d built 2026-12-11: receipts sent by SMS or e-mail by themselves (switched on by the church) or by hand; the
     year's giving statements to every member who gave, or to one; members who said no to messages and numbers on
     the stop list get none; exports of gifts, pledges, the cash book, online payments and receipts sent.
   - Part 7 done.
   - Then (owner, 2026-12-10): every number starts with the church's own code (COP-GR000001, COP-M00042), and the
     cash book, offering counts and remittances got numbers too. Next: part 8, projects and tasks.
8. **Projects and tasks** (paid extra): building projects and church programmes, tasks, owners, due dates, progress.
   - 8a built 2026-12-11: projects at a place (or one department there), each numbered and led by a member of staff;
     tasks given to staff with a due day; progress as tasks done; updates never changed; My tasks; the bell and the
     to-do list; a Projects coordinator role; exports. Opens only when the licence names "projects".
   - 8b built 2026-12-12: gifts and cash book entries can be for a project (open, at the place or above it); the
     project shows given, spent, in hand and what is left of its budget; it can be offered on the public giving page.
     Part 8 complete.
9. **Inventory** (paid extra): church property and equipment (assets register, custodians, loans), supplies and their stock.
   - 9a built 2026-12-12: the property register: numbered items at a place (or a department's), a member of staff
     who keeps each one, condition, loans to members or others with due-back days, repairs, letting go (sold, given,
     scrapped, lost, stolen), a history never changed, a Property and stores officer role, exports.
   - 9b built 2026-12-12: supplies at a place (or a department's), their stock as moves never changed (received,
     used, count differences, reversals), never below nothing, running-low warnings on the to-do list, exports.
   - Also built 2026-12-12: supplies valued at average cost and sent between places; property moved between places,
     with a book value over its working life and a photo; buying and selling linked to the church accounts.
     Part 9 done.
10. **Live stream and podcast** (paid extra): live services in the branded player (provider by default, self-hosted
    option), sermon archive with series, speakers and notes; the podcast self-hosted (audio and RSS feed from the
    church's own server or storage, for Apple and Spotify) or through a podcast host.
    - 10a (built): sermons with series, scripture, notes and the recording; live services scheduled, live, ended, kept
      as a sermon; public watch and sermon pages, playing in the provider's player (YouTube, Cloudflare Stream, Mux).
    - 10b (built, owner's request): Zoe sets each live stream up with the church's provider (Cloudflare Stream, Mux,
      or its YouTube channel), gives the server and key for the streaming software, ends it there and keeps the recording.
    - 10c (built): the podcast, kept by Zoe (audio on the church's server, the RSS feed for Apple Podcasts and
      Spotify, a public podcast page) or through a podcast host (links only); episodes from sermons.
    - 10d (built): self-hosted streaming on the church's own media server (MediaMTX: RTMP in, its player out; Zoe
      checks every stream key and viewer, and fetches each recording kept as a sermon). The live cast (owner's
      request): live audio from an Icecast or Shoutcast address on a `/listen` page, on the watch page and in the podcast
      feed as live items (Podcasting 2.0), for each live service marked as a live cast.
    - Cloud storage (built, owner's OK for the S3 driver package): podcast audio and recordings kept in the church's
      own Amazon S3 or S3-compatible storage (Cloudflare R2, Backblaze B2, Wasabi, DigitalOcean Spaces, SeaweedFS, Garage), chosen
      in Media → File storage. Zoe's addresses stay the same and answer with a time-limited link; files can be moved
      either way. Podcast artwork stays on the server. Tested against a real S3-compatible server (SeaweedFS 4.57) on
      2026-12-11: see docs/decisions/2026-12-11-s3-live-test.md.
11. **Member app (PWA)** (paid extra): profile and family, giving (MoMo), events and tickets, prayer requests, groups, live stream
    and sermons, notifications.
    - Owner 2026-12-11: members sign in with a code by SMS, a link by e-mail, a passkey after the first sign-in, or a
      password they choose. Anyone on the register (member, visitor, first-timer) whose phone or e-mail is on their
      record can sign in; a parent sees their children through the household. Changes a member makes to their own
      details wait for the office's approval (audited). Order: 11a sign-in, profile and family, push notifications;
      11b giving (MoMo, card) and events with tickets; 11c prayer requests, groups, sermons and live stream.
    - 11a sign-in (built 2026-12-11, server): member accounts apart from staff; SMS code, e-mail link, password,
      passkey; families sharing a phone choose who they are.
    - 11a profile (built 2026-12-11, server): own details and children's; changes wait for the office; phone
      notifications (Web Push).
    - 11a screens (built 2026-12-11): the member app at /my/ (installs as the church's app) and the office's
      "Changes from the app". 11a done; next 11b.
    - 11b (built 2026-12-11): giving by MoMo or card on the church's provider (gift on the member's record, own
      history) and events at the member's assembly and above (register, door code, pay a ticket).
    - 11c (built 2026-12-11): prayer requests sent from the app (to the pastors or the church, told on the bell; the
      member's own list, answered with a testimony or taken back), the member's groups and departments with their
      leaders, sermons and the live service (media extra). Menu: Home, Give, Events, Watch, More. Part 11 done.
12. **Release:** installer, signed updates, licences from SES Licensing (product `zoe`), installation guide.
    What the server needs is collected part by part in `docs/install-requirements.md`; the guide and installer are
    built from it. Owner 2026-12-12: all four install ways (Ubuntu script, Docker, Windows PC installer, Windows
    offline pack); updates by signed release ZIP plus an in-app "update available" notice; 12a → 12b → 12c.
    - 12a-1 (built 2026-12-12): `release:build` (committed code, hidden stamp, signed manifest with the version,
      screens, PHP libraries), view only when a guarded file changes, `licence:checkin` daily with the newest
      version shown on the Licence page and portal, `zoe:trace`. 12a-2 next: the licence server names the newest
      version per product; SES Licensing issues Zoe's extras and plans and publishes releases.
    - 12a-2 (built 2026-12-12): Suite licence server releases and plan products (Suite PR 348), SES Licensing 1.3.0
      (Zoe keys, Releases screen). 12a done.
    - 12b-1 (built 2026-12-12, owner: a full backup feature, free): the backup engine moved from the Suite to the
      platform (0.7.0); Zoe makes one every night (encrypted, newest 7 kept), checks the newest each week with a
      restore drill, has a Backups page (Back up now, Check the newest, Download) for `backups.manage` (owner, super
      admin, IT administrator), `zoe:backup`, `zoe:restore`, `zoe:backup:key`, `zoe:audit-key`. Off-site copies later.
      Next 12b-2: Ubuntu script and Docker; 12b-3: Windows installer and offline pack.
    - 12b-2 (built 2026-12-12): `installer/ubuntu/install.sh` (PHP 8.4, PostgreSQL 17, Caddy with https; a backup
      before every update; shared server with `--instance`) and `installer/docker` (Zoe, PostgreSQL, Caddy for https
      with `--profile https`); both travel in the release ZIP and are tested in CI (`packaging.yml`). Next 12b-3.

## Still to settle

- **SMS and WhatsApp costs:** whether message credit is sold in bundles or the church uses its own provider account.
- **Name checks** before launch: domains, social handles and a trademark search for "ZionEX Zoe".
- **Zoe's colours** (it is not a Suite edition, so it needs its own).
