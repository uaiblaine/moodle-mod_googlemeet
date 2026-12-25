# M10 manual test: who can enter a Calendar-created meeting

Stage M10 of `docs/recording-lookup-plan.md` (§3.12, decisions D10-D13). The owner runs it with
real Google accounts, on the staging site or on the mini cluster once its public address is up; the
results decide which lever the plugin uses. No plugin code is needed: the Meet API calls go through
Google's API Explorer ("Try this method" panel on each reference page), signed in as the organiser.

## Setup

- A test course with a new Google Meet activity "Teste M10", created by the plugin (so the Meet room
  comes from a Google Calendar event, as in production). Note the meeting code (`abc-defg-hij`).
- Accounts:
  - **O**: the organiser (the teacher's Workspace account that created the activity);
  - **A**: another user of the same Workspace;
  - **B**: an external personal Gmail account;
  - **C**: another external Gmail account, never invited;
  - **D**: a private browser window, not signed in to Google.

## Steps

1. **Today's default.** O opens the room in Meet, then Host controls (shield icon) and notes
   "Meeting access" (Open, Trusted or Restricted) and whether "Host management" is on. While O is in
   the room, A, B, C and D each try to join. For each, note: entered directly, asked to join, or
   was refused.
2. **Read the room through the API.** On
   https://developers.google.com/workspace/meet/api/reference/rest/v2/spaces/get, "Try this
   method", `name = spaces/abc-defg-hij`, Execute (signed in as O). Note whether it answers for a
   Calendar-created room, the `name` it returns (`spaces/...`) and `config.accessType`,
   `entryPointAccess`, `moderation`.
3. **Set Restricted through the API.** On `spaces/patch`, `name` = the `spaces/...` name of step 2,
   `updateMask = config.accessType`, body `{"config": {"accessType": "RESTRICTED"}}`. Note whether
   it is accepted and whether Meet's Host controls now show Restricted.
4. **Calendar guests.** In Google Calendar, open the activity's event, add A and B as guests, save
   and choose not to send invitations. A, B, C and D try to join again. Expected with Restricted: A
   and B enter directly, C asks to join, D asks or is refused. In the event's guest permissions, untick "See guest
   list" and note whether B, in their own Google Calendar, still sees A's address, and whether B got any e-mail. If the
   institution has a Google Group, add it as a guest too and let one member who is not a guest by name join.
5. **Space member as co-host.** On `spaces.members/create`, `parent` = the `spaces/...` name, body
   `{"email": "<C's address>", "role": "COHOST"}`. Note whether a Calendar-created room accepts it.
   C joins: does C enter directly, and can C admit D when D asks? Also try a member without a role
   (body `{"email": "<B's address>"}`) after removing B from the Calendar guests.
6. **Another institution (D13).** If possible, a teacher of another Workspace domain links that
   account in Moodle and creates an activity: note whether Google's consent screen lets them in,
   whether their admin had to allow the app, and which scopes the consent screen lists.
7. **Reset.** Patch `accessType` back to the value of step 1, remove the members and guests.

## Results to send back

| Step | Account | Entered directly / asked / refused | Notes |
|---|---|---|---|
| 1 | A, B, C, D | | default access level: |
| 2 | — | API answered? `accessType` = | |
| 3 | — | patch accepted? | |
| 4 | A, B, C, D | | |
| 5 | C, B | | can the co-host admit? |
| 6 | other domain | | consent / admin approval |
