# Zoe looks like ZionEX, in its own variation (2026-12-10)

**Owner, 2026-12-09:** the church app is a ZionEX product: a variation of the ZionEX logo and of the Suite's
interface and features, not a generic look; a shared package, "but it should be a variation". Features: the Suite's
shell and navigation, a Church Portal, its working tools, and its lists and exports, all free in the base licence.
**2026-12-10:** the app is renamed **ZionEX Zoe** (was Ecclesia) everywhere, licence key `zoe` included.

## Decided
- **The look comes from ZionEX Platform 0.4.0** (`@washeeb/zionex-office-ui`, `@washeeb/zionex-tokens`), not from
  this repo. Zoe's variation: wine-to-navy band, gold marker, stained-glass tiles, Church Portal, menu at the side.
- **Logo:** the ZionEX modules in wine with a cross cut from the centre module ("quiet cross"); favicon, app icons
  and the install manifest are made from it.
- **Server side** (`/api/shell`, `prefs`, `favourites`, `portal`, `search`, `problem-reports`, `export/{list}`):
  - The menu is built on the server from the person's permissions; the screens show nothing the server would refuse.
  - Personal settings (look, light or dark, favourites, portal) are kept per person and **not audited**: they change
    no church record, and dragging panels would bury the trail.
  - Report a problem works while the licence is read-only (writes its own audit row and outbox event) and can let
    support in (super admin or owner).
  - Export reads each list through its own screen's controller, so it never shows more; Excel and CSV are written
    in-house (no new Composer package), with a guard against cells that would run as formulas. Print stands in for
    PDF. Files are made in the app's storage: the system temp folder failed under `php artisan serve`.
  - Support and IT accounts are signed out after 15 quiet minutes; the screens send `X-Zx-Input-Age`, so the bell's
    own checks keep nobody signed in.
- **No Sunday assumption:** the portal shows today's date; service days come with attendance.
