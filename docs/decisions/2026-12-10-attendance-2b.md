# Part 2b: services, check-in and children's check-in (2026-12-10)

**Owner, 2026-12-10:** children's pick-up gets printed labels (child and parent tags), the code on screen and by
message, a photo check of who may collect the child, "and anything we missed". Part 2 is in the base licence: free.

## Decided, and why
- **Regular service times, started on the day.** Each assembly lists its services (Sunday 08:00 first service). The
  desk starts today's from the list, once per time and day (a second press opens the same service), or starts a
  one-off. Services are not made ahead by a scheduler: nothing runs in the background, and a cancelled Sunday leaves no
  empty service behind.
- **Check-in by member card or by name.** The card carries a QR code (`ZOE1-` and a random code, never the member
  number or id), so a lost card is replaced and the old one stops working. A USB or Bluetooth scanner types the code
  into the box; phones and tablets with a barcode detector (Chrome, Edge) use the camera. No new library was needed.
  By name, the clerk finds only people at assemblies where they record attendance; a member visiting from elsewhere is
  checked in with their card.
- **Checking in twice is harmless:** the first time stands, and the desk says so. A mistake is taken off with a reason
  and stays crossed out.
- **Headcount beside names.** Ushers count everyone in the hall; named check-ins are counted separately, since many
  people come without cards.
- **Children's check-in:**
  - One pick-up code per family visit (four characters with look-alikes such as 0/O and 1/I left out). It goes on the
    parent's tag and every child's label, on the screen, and by e-mail when the parent has an address. SMS and
    WhatsApp come with messaging (part 6).
  - Labels are 62 × 30 mm, one per page, printed from the browser (Brother QL and DYMO printers; any other printer
    prints one per sheet). A child's label shows the allergies. Care notes are for the room staff on screen, not printed.
  - A child is handed over with the code, to someone on the child's list (a member, with their own photo, or a named
    person whose photo is kept only if they agree) or to whoever brought them. Without the code, or to someone not on
    the list, staff may still release the child with a reason (audit trail). Each wrong code is counted on the
    check-in; after five, the code no longer works and only a release with a reason does. Lookups and collections are
    limited to 30 a minute.
  - Rooms take ages (the desk suggests the room that fits) and an optional capacity, which the desk refuses to pass.
  - A service cannot close while a child is still in. A child left from an earlier day is an urgent portal reminder.
- **Photos (part 2a deferred them):** a member's photo only with consent for photos (a guardian's for a child).
  Withdrawing consent deletes the photo. Photos are served privately (never cached). Erasing a person deletes their
  photo, card code, allergies and care notes, and takes their collectors off the list with names, phones and photos.
- **Kept out of the audit trail:** card codes, pick-up codes, photo paths, allergies, care notes and the names of
  non-members. The trail records that they changed.
- **Who:** `attendance.record` at the assembly runs the desks, services, service times and rooms, and keeps a child's
  collector list (as does `members.manage`). `attendance.view` sees services. `reports.view` with `members.view` gives
  the attendance report and "Not seen lately" (people who came before and have not been checked in for some weeks, at
  assemblies that record attendance, so that an assembly that never uses check-in does not list everyone).
- `built_part` is now '2b', so the permission editor shows the attendance and report permissions.
- `bacon/bacon-qr-code` is now a direct requirement (it was used through the platform package before).
