- 2026-12-11: part 6a merged (washeeb/zionex-zoe#11). Part 6b on branch `messages-6b`:
  - tables announcements and message_reminders; messages.created_by may be empty, and messages.made_by records
    what wrote it;
  - app/Domain/Messages/Announcements and Reminders; AnnouncementController; reminder endpoints on
    MessageController;
  - `zoe:messages` now writes the day's reminders first;
  - audience: age_min, age_max, absent_weeks;
  - pages Notices (Messages tab) and the reminder cards on Message settings (now "Message settings & reminders");
    Create → Notice;
  - built_part '6b'.
  Tests: server 97 (4 new), web 18 (1 new).
- Checked in the browser on a temporary church (dev database emptied after):
  - a district notice put up and shown;
  - "Send as e-mail" filled in from the notice;
  - "Aged 60 and over" chose the right member;
  - a birthday greeting switched on by e-mail; run by hand, it went to that member alone, and a second run wrote
    nothing.
  - Two bugs found and fixed; see the decision note.
- Still to come from part 6: push (with the member app, part 11) and WhatsApp (needs a church's WhatsApp Business
  account).
- Next: part 7 (giving and finance, paid extra).
