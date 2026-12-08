# Part 1c, server side: the back-office API (2026-12-09)

**Built:** everything the back-office screens read and change, before the screens themselves (second PR of 1c).

**Decided, and why:**
- **Colours (owner, 2026-12-09):** royal wine (#9F1239) with gold highlights (#C9A227) on the ZionEX navy. Wine reads
  as church and stays far from the Suite editions' colours.
- **The wizard starts with the licence**: until a licence is entered nothing in the church can change, so the steps
  are licence, church details and logo, structure (levels used, first assemblies), departments, role titles, the
  super admin's own second step, and a test e-mail (owner: "add any missed one"; the test e-mail proves sign-in codes
  will arrive). Only the super admin and owners run it.
- **Staff added in the back office choose their own password at first sign-in.** The password typed by whoever adds
  them is a starting one. Until they change it, everything but the password change answers 403.
- **Managers can set a temporary password and clear someone's second step** (lost phone), never for a higher role;
  both are audited, and clearing removes passkeys too.
- **The bell**: the super admin and owners are told each time the SyncLytics support account signs in.
- **Each list shows only what the person may see.** Structure: the places they cover, with the places above by name
  only; staff: those holding a role where they may see staff; groups: those they may see. Department heads and group
  leaders see the places their department or group meets at.
- **Levels in use**: a church can switch areas or districts off (single churches and small denominations); they can
  be switched off only when none is open.
- **Logo**: PNG, JPEG or WebP up to 1 MB, never SVG (it can carry scripts); served with `nosniff`.
- **The role editor offers only permissions whose screens exist** (`ecclesia.built_part`); roles keep the later ones
  and say how many are waiting.
- **Appointing down the line**: anyone who runs events can check people in, and church administrators can send
  messages, so administrators and pastors can appoint the roles that work under them (a test pins this chain).
- **Found and fixed:** an older test read "the" audit row without an order, which PostgreSQL may return either way.
