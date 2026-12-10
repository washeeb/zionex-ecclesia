# Church codes on every number (2026-12-11)

Owner, 2026-12-10: "receipts numbering and things of that sort should be peculiar to the church name so that no two
churches would have same receipts". Asked which numbers: receipts, ticket receipts, member numbers, care case
numbers, "report numbers and anything missed". Asked where the code comes from: **the church picks it**.

## Decided, and why
- **Each church has a code**, 2 to 8 letters or digits (COP), on Church details. A new church starts with the
  initials of its name (Grace Chapel International: GCI). Zoe runs one church per installation and cannot see other
  churches, so it cannot promise that two churches never pick the same code; picking their own initials makes it
  unlikely, and the code can be changed. A code issued with the licence was offered and not chosen.
- **Every number starts with it**:
  - gift receipts COP-GR000001 and ticket receipts COP-ER000001 (ticket receipts now come from the church's counter,
    as 7a planned, and go on from those already given);
  - member numbers COP-M00042, care cases COP-C00001, event registrations COP-E0001;
  - new: cash book vouchers, COP-PV000001 for money out and COP-RV000001 for money in (a reversal is the opposite
    kind), offering count sheets COP-OC000001 and remittances COP-RM000001;
  - the online payment reference sent to the provider (COP-…).
- **Numbers already given keep their code.** Receipts, vouchers, counts and remittances store the whole number when
  it is given, so changing the code later changes only the numbers to come. Member, care case and registration
  numbers are shown with today's code (they are kept as plain numbers).
- **Searching by number** still works however it is typed: COP-M00042, M00042, m42 or 42 (and an old code). Erasing a
  member accepts the number in any of these forms.
- **Printed sheets** (offering counts, budgets, income and expenditure, rotas, service plans) now say which church
  they are from, with its code, and when they were printed. Before this they named no church at all.
- Rows already in the database got their voucher, count and remittance numbers in date order (a migration, not a
  seeder).

## Found and fixed on the way
- The message screen's people search showed a member's bare number ("12") instead of M00012, and so did the
  recipients list and the giving statement. They now show the full member number.
