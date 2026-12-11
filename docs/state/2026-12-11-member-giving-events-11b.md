# Member app giving and events (11b), 2026-12-11

Built (branch member-giving-events-11b):
- **Giving** (`/my-api/giving`, `/my-api/give`): funds, projects at the member's places, amount; paid on the church's
  provider page (MoMo or card) through the existing OnlinePayments. The member is passed by the server
  (`$d['member']`), stored on `online_payments.member_id` (new column, indexed), and `Giving::recordOnline` puts the
  gift on the member's record (receipt as before). History: the member's own gifts (online and at church), this
  year's total. Needs the giving extra and online giving open, as the public page.
- **Payment result** (`/my-api/payments/{reference}`, page `/my/payment?ref=`): settles with the provider and says
  what happened; only payments with the member's id. The screen asks again every 5 s, 10 times, while pending.
- **Events** (`/my-api/events`, `events/{id}/register`, `registrations/{id}/pay`): published, not over, at the
  member's assembly or a place above it (`Events::placesFor`). `Events::registerMember` books through the same path
  as the desk (`book()`, actor = the member, `registered_by` null): seats, ticket limits, waiting list, e-mail
  confirmation. Door code shown; a paid ticket can be paid online when event payments are open.
- PayController::notifyUrl is now public static (shared with the member app).
- Member app menu: Home, Give, Events, My details, Settings.
- Tests: server MemberGivingTest (4); web MemberApp.test.tsx (+3). Seen at phone size with sample answers
  (temporary page, deleted).

Next: 11c prayer requests, groups, sermons and live stream in the member app.
