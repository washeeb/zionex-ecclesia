# Connecting a church's own payment gateway

Zoe works with Hubtel, Paystack and Flutterwave as they are. A church that has its own payment gateway, or had one
built, can use it too if the gateway does the three things below. In Zoe, choose **Our own payment gateway** under
Giving → Online payment settings, and fill in the two addresses, the access token and the notice signing secret.

Amounts are always whole **minor units** (pesewas: GHS 12.50 is `1250`), with a three-letter currency code.
Both addresses must start with `https://`.

## 1. Start a payment

Zoe sends `POST {start address}` with the header `Authorization: Bearer {access token}` and this JSON:

```json
{ "reference": "ZOE-…", "amount_minor": 1250, "currency": "GHS", "description": "Tithe",
  "name": "…", "email": "…", "phone": "…", "return_url": "https://…/give/done?ref=ZOE-…",
  "notify_url": "https://…/payments/notice/custom" }
```

The gateway answers `200` with `{ "checkout_url": "https://…", "provider_ref": "…" }`. Zoe sends the payer to
`checkout_url`. When they finish, the gateway sends them to `return_url`. `provider_ref` is optional.

## 2. Tell a payment's state

Zoe sends `GET {state address}?reference=ZOE-…` with the same token. The gateway answers with
`{ "status": "paid" | "failed" | "pending", "amount_minor": 1250, "currency": "GHS", "provider_ref": "…", "channel": "momo" | "card" | "bank" }`.

Zoe records nothing until this answer says `paid` with the same amount and currency. An answer with a different amount
is set aside for the church to look into.

## 3. Send notices (recommended)

When a payment ends, the gateway sends `POST {notify_url}` with the JSON `{ "reference": "ZOE-…" }` and the header
`X-Zoe-Signature`, the HMAC-SHA256 of the exact body with the notice signing secret, in hex. Zoe answers `200` and
then asks the state address (step 2), so a notice only makes the payment show sooner. Without notices, Zoe asks
about waiting payments every five minutes.

## Before going live

- The Zoe server must be reached over https: providers send payers back, and send their notices, only to https.
- Hubtel answers only servers whose address is on the account's allow-list. Ask Hubtel to add the server's address.
- For Paystack and Flutterwave, put the notice address shown on the settings page in the dashboard's "Webhook URL".
