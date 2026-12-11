# Member sign-in, 2026-12-11

**Owner decided:** members sign in with a code by SMS, a link by e-mail, a passkey after the first sign-in, or a
password they choose; anyone on the register whose phone or e-mail is on their record can, with nothing for the
office to do. Changes members make to their details wait for the office (next PR). Paid extra `member_app`.

**How, and why:**
- **Apart from staff.** A separate guard, accounts table and passkeys table, so nothing a member holds can open the
  back office; `/api` stays staff-only. The account holds no personal details: they stay on the member's record,
  where erasing on request (Act 843) already reaches them.
- **No looking people up.** The answer to "send me a code" is the same whether or not the number or address is on
  the register, and nothing is sent when it is not.
- **Families share phones.** A code or link reaching several open records lets the person choose among those only,
  showing first names and an initial.
- **Closed records** (moved away, died, left, erased) cannot sign in, and a member signed in when their record is
  closed is signed out at their next step.
- **Codes and links** work once and briefly (10 and 15 minutes), only their hashes are kept, and sending is limited
  to 3 per 10 minutes per phone or address. Passwords follow the staff rule (12+ characters, mixed).
