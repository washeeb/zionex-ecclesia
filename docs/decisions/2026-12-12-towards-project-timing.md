# "Towards a project" picker: wait for the list before forgetting (2026-12-12)

## Found
- The Projects web test "offers the projects of the place…" failed about one full-suite run in seven, after
  about 75 ms. It checked that the choice had been forgotten as soon as the box disappeared. But the forgetting happens
  in an effect that runs after the box disappears, so the check sometimes ran too early.
- The same code had a real fault. The picker started with an empty list, so it cleared a project already chosen before
  the place's list had even loaded. It also used the previous place's list until the new one arrived.

## Decided
- The picker keeps the list together with the place it was loaded for. Until the current place's list has arrived,
  it shows nothing and forgets nothing. After that, it forgets only a choice the place really does not have.
- The test waits for the forgetting itself. A new test proves a chosen project is kept while the list is loading;
  it fails against the old code.
