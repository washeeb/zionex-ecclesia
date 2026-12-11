# Member app prayer, groups, sermons and live (11c), 2026-12-11

Built (branch member-prayer-groups-media-11c). Part 11 (the member app) is complete with this.
- **Prayer requests** (`/my-api/prayers`, `prayers/{id}/answered`, `prayers/{id}/withdraw`): `Prayers::recordForMember`
  records at the member's own assembly, `from_app` true (new column, indexed with member_id), `received_by` null,
  audited as the member. Sharing: pastors or church (name may be left out for the church). Those with care.manage
  there get the bell (`PrayerRequestSent`, "Sent from the member app."). The office list says "The member, in the
  app" as who took it down. The member sees only what they sent (`Prayers::sentBy`), says it was answered (with a
  testimony) or takes it back.
- **Groups** (`/my-api/groups`): their open group memberships (kind, place, role, since, leaders and assistants by
  name, last meeting) and departments. Read only.
- **Sermons and live** (`/my-api/live`, `sermons`, `sermons/{id}`, `sermons/{id}/video.mp4`): as the public pages,
  with the media extra, but not tied to the public-pages switch. Player addresses from `Player::embed`; own-server
  recordings stream with byte ranges; live audio when a live cast is on.
- Member app: Watch and sermon pages, Prayer, Groups, More (My details, Prayer requests, My groups, Settings).
  Bottom menu: Home, Give, Events, Watch, More.
- Tests: server MemberCommunityTest (4); web MemberApp.test.tsx (+3). Seen at phone size with sample answers
  (temporary page, deleted). Install requirements: giving and media notes for the app (11b's was missing; added).

Next: part 12, release (installer, signed updates, licences from SES Licensing, installation guide).
