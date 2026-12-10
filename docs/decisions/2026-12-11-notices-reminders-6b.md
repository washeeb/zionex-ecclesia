# Part 6b: notices, automatic reminders, and choosing by age and attendance (2026-12-11)

Free (part of the base licence).

## Built
- **Notices** (`announcements.manage`, which now shows in the role editor):
  - A notice belongs to a place. It shows there and at every place under it (a district's notice reaches its
    assemblies), from its first day to its last, or until it is taken down.
  - Staff who see members, events or messages at a place read the notices there, including those from the places
    above it. Drafts are seen only by those who may put notices up at that place.
  - Taking a notice down needs a reason (audit trail). It is never deleted.
  - "Print the notices" prints what shows at one place on one day, for reading out in church or the notice board.
  - "Send as SMS" and "Send as e-mail" open a new message with the notice's words.
- **Automatic reminders**, each switched on by itself on the Message settings page (those who keep the church's
  details), with its channel, wording, days before, and time of day:
  - rota: those asked or confirmed on a rota day;
  - event: members registered (confirmed) for a published event;
  - birthday: active members on their birthday (29 February birthdays on 28 February in other years).
  - Once a day, at the set time in the church's time zone, `zoe:messages` writes one message per rota and day, one
    per event, and one for the day's birthdays. Each kind is claimed in one update (`last_run_on`), so two runs in
    the same minute do not write it twice.
  - These messages then go like any other. Consent, the stop list, one-per-number and the delivery reports all
    apply, and they show in the Messages list as "Automatic reminder".
  - The message is for the people the reminder names, not for whoever has the writer's reach (there is no writer:
    `created_by` is empty and `made_by` says which reminder).
  - Without an SMS provider a reminder can only be switched on by e-mail.
- **Choosing who** (any message): by age (from the date of birth; members without one are left out when an age is
  asked for), and by not being seen at a service for so many weeks (no check-in in that time, or never).

## Not built, and why
- **Push** needs the member app (part 11): there is nothing to push to yet.
- **WhatsApp** needs a WhatsApp Business account per church, approved by Meta, and message templates approved before
  use. This matches the check-in codes in part 2, which also wait for it.
- **Choosing by giving** waits for giving (part 7).

## Found in the browser check, and fixed
- **Publishing a notice from the screen was refused, even for the super admin.** The API loads a notice with only
  its place's id and name, and the permission check needs where the place sits in the structure.
  - The check now reads the place whole.
  - A test now goes through the API (put up, then take down, and the refusal for a place above), not only through
    the domain service.
- **The refusal was not shown on the screen.** The dialog's own buttons (put up) now show their errors.
- **Birthday e-mails had a clumsy subject.** It is now "Happy birthday"; other reminders read "A reminder: …".

## Test set-up
- With every web test file running at once, a lazily loaded page could take more than the testing library's
  default one second to appear. Tests failed at random, including ones untouched by this part.
  - The wait is now 5 seconds and the per-test limit 20 seconds (`testSetup.ts`, `vite.config.ts`).
  - Three runs in a row pass.
