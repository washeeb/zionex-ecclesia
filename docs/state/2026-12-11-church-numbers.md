# State: church codes on numbers, 2026-12-11

Built on branch `church-numbers` (between parts 7 and 8):
- Server: `churches.code`; `Church::codeOf`, `suggestCode`, `forgetCodes`; `Numbers::next` puts the code first;
  `Member::numberFrom` for searches; `voucher_no` on `finance_entries`, `number` on `offering_counts` and
  `remittances` (given by the models when created); ticket receipts from `Numbers` (`ticket_receipt`); migration
  `2026_12_19_100001_add_church_codes_and_numbers`.
- Web: "Church code" on Church details; vouchers in the cash book, numbers on counts and remittances;
  `setSheetChurch` puts the church and print time on every printed sheet.
- Tests: `tests/Feature/ChurchNumbersTest.php`; `financeChurch()` moved to `tests/Pest.php`.

Next: part 8, projects and tasks (paid extra).
