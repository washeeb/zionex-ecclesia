# State: online payments (7c), 2026-12-11

Built on branch `payments-7c`:
- Server: `payment_settings`, `online_payments`; `App\Domain\Payments\OnlinePayments` and `Gateways\{Hubtel,Paystack,Flutterwave,Custom}`;
  public `PayController` (`/give`, `/give/done`, signed `/pay/event/{id}`, `/payments/notice/{provider}`);
  `Api\PaymentController` (settings, list, ask again); `EventController::payLink`; `zoe:payments` every five minutes;
  to-do item for amounts that differ; menu pages "Online payments" and "Online payment settings".
- Web: `pages/giving/Online.tsx`; "Or let them pay online…" in the event take-payment dialog.
- Tests: `tests/Feature/OnlinePaymentsTest.php` (all four providers faked); `web/src/Online.test.tsx`.

Next: 7d, receipts and statements by SMS or e-mail, and exports of gifts and the cash book.
