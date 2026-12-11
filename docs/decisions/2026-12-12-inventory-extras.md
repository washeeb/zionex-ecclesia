# Inventory extras: value, moves between places, photos, the accounts (2026-12-12)

The owner asked for what 9a and 9b had left out to be built as well: valuing supplies, sending them between places,
linking deliveries to the accounts, and whatever else was missing. From 9a's list that meant book value, photos, and
moving items between places. All of it is part of the paid extra `inventory` and is in PR 21 with 9b.

## Decided, and why
- **What supplies are worth: average cost.**
  - Each move carries the value it adds or takes away. A delivery adds what it cost. Using, counting short or
    sending away takes the average cost.
  - Taking the last of a supply takes all the value left, so rounding never strands pennies.
  - A gift, or a count that finds more, comes in at the average cost (nothing if there is no cost yet).
  - Average cost suits supplies that are mixed on one shelf. FIFO would mean following every batch, which nobody does
    for communion cups.
  - A reversal takes back its value, never below nothing.
- **Sending supplies to another place.**
  - Two moves that pair: "sent" here, "arrived" there, with the same value.
  - At the other place they go on the supply of the same name, or a new one is made.
  - It is refused when the other place counts that supply in another measure, or no longer keeps it.
  - The person must look after supplies at both places.
  - Reversing either side undoes both. It is refused once the other place has used what arrived.
- **The church accounts (needs `giving` in the licence too; `finance.manage` at the account's place):**
  - a supply delivery with a cost can be recorded as an expense in the same step;
  - property bought can be recorded as an expense, dated the day it was bought;
  - property sold can be recorded as income.

  The cash book's own rules still apply: approval of large expenses, a cash box cannot pay what it does not hold, and
  dates no older than a year (so an old purchase cannot be entered as this year's expense). If the accounts refuse,
  nothing is kept in inventory either. Undoing a delivery reverses its expense. An expense still waiting for approval
  has to be turned down in the accounts first.
- **Book value of property: straight line over a working life.**
  - The working life in years is optional. Without it the item stays at cost, and let go it is worth nothing.
  - The register shows the total cost and the total book value.
  - Straight line is what small charities and churches use. Other methods are an accountant's choice; the cost, the
    day bought and the working life are kept, so a different method can be added later.
- **Moving property between places:**
  - "Move it" picks another place (or a department's care there) and where it is kept;
  - it is written in the item's history, and whoever keeps it still keeps it;
  - not while it is lent out;
  - the person must look after property at both places.
- **A photo of each item:**
  - one per item; PNG, JPEG or WebP up to 2 MB;
  - kept on the private disk like members' photos;
  - shown only to those who can see the item;
  - adding or removing it goes in the history.

## Still not built, and why
- **Several photos or receipts per item:** one photo is enough to know an item again and to show an insurer. Scanned
  receipts belong with documents in a later part.
