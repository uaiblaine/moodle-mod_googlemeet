# UX/UI review: findings to brainstorm later

Stage M9 of `docs/recording-lookup-plan.md`. Each finding names the page, what the owner or the
session saw, and the evidence (screenshot in this folder or a code reference). No decision is
taken here: this is the input of a later brainstorm.

## Findings

### F1 The manual sync button does not look like a button (2026-10-21) — FIXED f0ca480

- Page: activity view, sync panel under the recordings list (teacher linked to the organiser's
  Google account), owner's staging site, Moodle 5.2.
- Seen: "Sincronizar com o Google Drive" renders as plain text next to "Última sincronização"; the
  owner could not find it and reported the sync button as missing.
- Evidence: `2026-10-21-recordings-cards-sync-panel.png`; the button is a core `single_button`
  rendered into `.googlemeet-sync-action` (`classes/output/recordings_list.php`,
  `templates/syncbutton.mustache`, `.googlemeet-sync-action .btn` in `styles.css`).
- Cause: `new single_button(..., 'post', true)`; core 5.2 takes the button type there, so `true`
  became the class `btn-1` (no style). Now `single_button::BUTTON_PRIMARY`.

### F2 The sync panel sits at the end of the page (2026-10-21)

- Page: activity view. The panel comes after the whole recordings list, so with many recordings
  the only manual sync control is far below the fold.

### F3 Recording card titles repeat the activity name (2026-10-21)

- Page: activity view, cards. Both cards read "Bate-papo Moodle"; only the date in the thumbnail
  tells them apart ("Qua.. 21 Out", "Ter.. 20 Out").

### F4 Double period in the weekday abbreviation (2026-10-21) — FIXED f0ca480

- Page: activity view, card thumbnail: "Qua.. 21 Out", "Ter.. 20 Out". The pt_br abbreviated
  weekday already ends with a period and the format adds another.

### F5 A recording outside the schedule looks like a class (2026-10-21)

- Page: activity view. The 20/10 card is the 17:06 test recording, outside every session window
  of the current schedule (10:45-11:00), shown exactly like the 21/10 class recording. This is the
  case §3.7 (main recordings and extras) addresses.
