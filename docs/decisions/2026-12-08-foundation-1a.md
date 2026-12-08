# Part 1a: the app, the church structure and licensing (2026-12-08)

**Built:** a Laravel 13 app (`server/`), the church and its structure, licensing with the platform, and the set-up
commands.

**Decided, and why:**
- **One church per installation** (`churches`, the tenant) with a tree of `church_units`: head office, area,
  district, assembly. Owner chose denomination-ready. Levels below head office are optional, so a single church is
  head office plus one assembly and a district can sit straight under head office. A unit's parent must be higher.
- **Units close, never delete**, so attendance and giving keep their place in history. A unit closes only after the
  units under it; head office never closes.
- **Assemblies count against the licence's `branches` limit** (the key format is shared with the Suite; branches is
  the place limit there too). Districts and areas are free: they hold no members.
- **Paid extras are licence features** (`giving`, `projects`, `inventory`, `media`, `member_app`), opened only when
  the key names them, as the Suite's paid add-ons are. "All features" (`features: null`) does not include them.
- **Licence = platform rules + this app's records.** `App\Domain\Licensing\Licence` reads the key and the
  installation from the database and passes them to `LicenceRules`; product `ecclesia`. A ZionEX (Suite) key, or a
  key from before products were named, is refused with a plain message.
- **Every change goes through the platform Recorder**, whose guard is the licence: nothing changes while the
  installation is unlicensed or read-only. Installing and activating run outside the guard.
- Codes for units come from the name (`ADENTA` from "Adenta Assembly"), made unique with a number; they can be typed.
- The `users` table from the Laravel skeleton is left as it is until part 1b (staff and sign-in) rebuilds it with
  UUIDs and church scope.
