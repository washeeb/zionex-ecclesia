# State: old purchases in the accounts, 2026-12-12

Branch `old-purchases`:
- `Finance::record` takes `records_reach` and calls `dayWithinRecords`: older than a year is allowed only on or after
  the account's first entry that was not turned down.
- `Inventory\Money::record` always passes `records_reach`.
- The property form explains the rule under "Also record it in the church accounts".
- Test: `InventoryMoneyTest` (an old purchase is refused before the records begin and accepted once they reach back;
  one older than the first entry is still refused).

Next: part 10, live stream and podcast.
