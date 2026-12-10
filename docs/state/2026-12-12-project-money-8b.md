# State: money for a project (8b), 2026-12-12

Built on branch `projects-8b`:
- Server:
  - migration `2026_12_21_100001_link_money_to_projects`: `project_id` on gifts, finance_entries and
    online_payments; `projects.give_online`;
  - `Projects::moneyOn`, `towards`, `forMoney` (checks: open, at the place or above it) and `money`;
  - `Giving::record` / `recordOnline` / `reverse` and `Finance::record` / `reverse` carry the project;
  - `OnlinePayments::startGift` takes `project_id` (only projects with give_online);
  - `GET /api/projects/towards?unit_id=`;
  - the project page returns `money` and `money_lists`;
  - the gift and cash book lists filter by `project_id` and return `project`;
  - `zoe.built_part` is 8b.
- Web:
  - `pages/projects/Towards.tsx` (the "Towards a project" picker), used on the gift and cash book forms;
  - a Money card on the project page;
  - the "offer it on the giving page" box;
  - the gift and cash book lists show "For …" and filter with `?project=`.
- Tests: `tests/Feature/ProjectMoneyTest.php` (3 tests); 2 more in `web/src/Projects.test.tsx`.

Part 8 is complete. Next: part 9, inventory (paid extra): property and equipment, supplies and their stock.
