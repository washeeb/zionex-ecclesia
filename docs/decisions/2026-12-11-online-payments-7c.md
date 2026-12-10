# Online payments (part 7c)

**Asked:** members give, and pay event tickets, from their phones through Hubtel, Paystack, Flutterwave or a church's
own gateway (owner, 2026-12-11: all of them as options). This is part of the paid extra "giving".

**Decided**
- One provider per installation, chosen on a settings page. Keys are kept encrypted, never shown back (only "saved"),
  and kept out of the audit trail. A blank key keeps the saved one. Opening the giving page or pay links needs every key.
- **Zoe believes only the provider itself.** The return page, provider notices and a five-minute scheduler
  (`zoe:payments`) all do the same thing: ask the provider about the reference. A notice is only a hint. Paystack,
  Flutterwave and own-gateway notices are also signature-checked; Hubtel's are not signed, so asking is what makes them safe.
- Recorded once: the payment row is locked and re-checked inside one transaction. A paid gift has the method "online"
  (not offered for hand entry), no recorder, and a receipt only when the giver gave a name. A paid ticket gets the
  usual ER receipt with "Paid online".
- A different amount or currency becomes "Amount differs", records nothing, and appears on the to-do list of those who
  record giving. Waiting payments with no word for two days become "Expired".
- Event pay links are signed URLs, good for 14 days, made from the take-payment dialog. Nobody can make one up for
  another person's ticket.
- The own-gateway contract is in docs/payment-gateway.md. Its addresses must be https.
- Paystack and Flutterwave need an e-mail address, so the giving page asks for it only with those two.

**Not done here (7d):** sending receipts by SMS or e-mail; refunds through the provider (a refund is recorded by hand
as before).
