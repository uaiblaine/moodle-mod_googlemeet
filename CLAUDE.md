# Claude instructions for `mod_googlemeet`

This file is auto-loaded as context whenever Claude works in this plugin's
directory tree. **Fleet-wide standards live in `~/dev/CLAUDE.md`** (coding
style, CI gates, lang-string rules, the `mdl` environment, git rules) — do not
repeat them here. This file keeps only what is true for this plugin, as rules
with a one-line reason each; keep it under ~250 lines. Measurements, incidents
and audit reports go to `docs/` (export-ignored) with a pointer from the rule.

Plugin context: a Moodle **activity module** ("Google Meet™ for Moodle") that creates Google
Meet rooms through the Google Calendar API, lists the sessions, finds their recordings (with Meet
transcripts and "Notes by Gemini") through the Meet meeting records and a Drive search by name, and
optionally analyses a recording with the Google Gemini API (summary, key points, chapters, practice
questions published to the question bank). It owns 17 tables (`db/install.xml`), seven of them keyed
to a user (notification log, recording subscriptions, viewing progress, practice attempts,
attendance, meeting guests, Google accounts). It talks to Google
through a core OAuth 2 issuer (`\core\oauth2\rest`) and to Gemini with an admin API key. Supports
Moodle **5.2 and 5.3** (`$plugin->requires = 2026042000`, `$plugin->supported = [502, 503]`).
CI is the moodle-an-hochschulen reusable workflow, one job per supported branch in
`.github/workflows/ci.yml` — **update those jobs when `supported` changes**.

**Lineage.** A fork of `hyukudan/moodle-mod_googlemeet` (itself a fork of
`ronefel/moodle-mod_googlemeet`), started from upstream 2.30.1, that diverged for good: no
upstream releases are merged, and the repo follows the fleet standards only. Credits stay: keep
every third-party `@copyright` line where it is and the README's Credits section; new files
carry the fleet copyright. Clean installs only (owner decision 2026-10-13): nothing upgrades into
`2026042000` (upstream sites uninstall first), so no code may serve rows only an earlier build could
write; releases after it upgrade through `db/upgrade.php`. Restores of older backups (upstream included)
are still real input. GitHub
releases only: the moodle.org entry of `mod_googlemeet` belongs to upstream, so no release
workflow publishes there.

## Agent orchestration budget (fleet rule, repeated here on purpose)

Section 6 of `~/dev/CLAUDE.md` (`moodle-dev/CLAUDE.fleet.md`) is the authority and says why.
This short copy reaches sessions that do not load that file: cloud sessions and checkouts
outside `~/dev`. Every subagent gets the model and effort of its role from its agent
definition, and none runs on the session model.

| Role | model | effort | agent |
|---|---|---|---|
| Mechanical sweeps, greps, renames, counts, log reading | `haiku` | `medium` | `fleet-sweeper` |
| Checklists against evidence (handoff counts, spec lines against a sweep log, lang lockstep) | `haiku` | `high` | `fleet-checker` |
| Readers, measurers, graders | `sonnet` | `medium` | `fleet-reader` |
| Refuters and verifiers of a blocking finding | `sonnet` | `high` | `fleet-verifier` |
| Well-scoped implementation (established cause, settled design, written recipe) | `sonnet` | `medium` | `fleet-fixer` |
| Non-trivial implementation (open design, several files, long tasks) | `opus` | `medium`, `high` for tier 3 | `fleet-implementer` |
| Consolidators, critics, estimators, ADR and documentation drafters | `opus` | `medium` | `fleet-synthesist` |

- Launch the `Agent` tool with `subagent_type: "fleet-*"`; the definition carries the role's
  model and effort (`mdl claude-setup` installs them). Where they are not installed, pass
  `model` and `effort`. Aliases only; never `fable`; raise an implementer to `high` for a tier-3
  change (SQL, upgrade steps, privacy, web services, authentication, capabilities, file serving),
  to `xhigh` only for a long-horizon task whose prompt says why; never `xhigh`/`max` on Sonnet or
  Haiku.
- No long command inside a subagent: `mdl ci --matrix`, `mdl mutate` and Behat run from the
  main session in a background Bash command; a subagent runs the fast gate its prompt names and
  reports the command with its counts.
- Workflows only on the user's opt-in, every `agent()` with `agentType: 'fleet-*'`, under 10
  agents. Advisor off by default.
- Check once, in proportion: the tests of what you changed once, the tier's gate once on the
  final head, no benchmark or re-run of a passing test unless asked. Checks a rule requires
  (refusal tests, mutation sweep) stay, and a tier-3 change or a bug that is hard to reproduce
  gets as much checking as it needs.
- Do what was asked; list other work worth doing at the end and leave it alone. The same defect
  at a sibling is part of the fix.
- Think independently: another agent's finding or objection is a claim to check against the
  source, not an order, and only the owner authorises a commit, a push or a merge.

## Commands

```sh
mdl ci moodle-mod_googlemeet --matrix --behat      # the pre-merge gate (5.3 full, 5.2 one DB)
mdl ci moodle-mod_googlemeet --branch MOODLE_503_STABLE --php 8.4 --only phpcs,phpdoc
mdl phpunit m502 mod_googlemeet                    # once the plugin is mounted (plugins.conf)
mdl grunt m502 mod/googlemeet                      # rebuild amd/build (commit with src)
```

In a Claude Code cloud session none of `mdl`, the stacks or `~/dev/CLAUDE.md` exist; use `mpci`
(see `moodle-dev/cloud/README.md`) and leave the merge to the owner after the local matrix.

Plugin CLI scripts (all `CLI_SCRIPT`, run from the Moodle root): `cli/backfill_chapters.php`,
`cli/backfill_questions.php`, `cli/process_transcripts.php`, `cli/cleanup_orphans.php`,
`cli/probe_recording_sources.php` and `cli/probe_meeting_rules.php` (both read-only).

## Code layout

```
lib.php                      Moodle callbacks only (no locallib.php; new logic goes to classes/)
classes/client.php           Google OAuth 2 client (Calendar, Drive), per-teacher tokens
classes/rest.php             \core\oauth2\rest endpoints for Calendar/Drive/Meet
classes/gemini_client.php    Gemini REST + File API upload (core \curl::put, see gotchas)
classes/ai_service.php       analysis orchestration; classes/question_service.php practice questions
classes/external.php         legacy WS class (mod_googlemeet_external); classes/external/* newer WS
classes/local/               sync_manager, calendar_sync, attendance/*, participation/*, ai_review, report_builder,
                             recording_cleanup (cascade delete, trash), reminders, impersonation,
                             recordings, recording_locator (Meet records, session windows, placement),
                             recording_sharing (the Drive link permission), recording_link + drive_videos
                             (a recording linked by hand), meeting_rules (automatic recording, transcription
                             and notes of the room, and closing it), meeting_people (who is invited),
                             meeting_guests (the guests of the event), organiser_client (acting on Google
                             as the organiser in a task), room_creation (the room of an activity that has
                             none), access_list (whom restrictions let in), group_fence + group_choice (the activity
                             of one group), group_set + group_activities (the activities of all the groups), group_changes +
                             activity_state (one change given to the others), group_criteria, schedule_check (what
                             is wrong with dates, for both forms), meeting_rules_form + room_settings (the rules in both forms), class_recordings (what counts
                             as a class), recording_notes, erased_texts, http (every outbound client),
                             recording_format/progress/search/media, schedule, schedule_zone,
                             stale_recurrence, materials, room_entry (+ clear_url), view_page
                             (header, logout/sync/subscribe actions), google_accounts (whose a Google account is) +
                             google_account_links (its one writer), _client/_proof (asking Google), _access, _observer (accounts.php)
classes/output/              hero (hero, room CTA, continue watching, progress summary),
                             recordings_list, recording_hub (static builders); mobile; *_page renderables
classes/task/                19 scheduled/adhoc tasks (autosync, notifications, AI, attendance, sharing, rules, guests)
classes/privacy/provider.php metadata + request + userlist providers for all user tables
templates/, amd/src/         recording hub, recordings table, practice, AI review UI (DOM API, no jQuery)
backup/moodle2/              backup/restore (AI content travels without user data)
```

## Versions

`$plugin->version` lives in the fleet's 5.2 namespace: `20260420XX` (first release
`2026042000`), the counter `XX` raised by one per change that needs a bump, on the single `main`
branch that serves both 5.2 and 5.3. Release strings are `v5.2-r<N>`. Version bump plus
`CHANGELOG.md` in the same commit as JS rebuilds, services or DB changes. `db/upgrade.php` steps
are numbered in the `20260420XX` namespace above `2026042000` (the first is `2026042004`) and edit
`install.xml` in the same commit.

## Architecture gotchas

- The organiser is `googlemeet.creatoruserid`, resolved only through `classes/local/creator.php`;
  add, edit and restore accept an organiser e-mail only when the acting user may name it, and
  `resolve()` never writes. Cron impersonates whoever it returns, so never bypass it.
- Only the organiser or `moodle/site:config` changes the room URL and the recording filter, and
  `googlemeet.searchname` is the name one of them last saved: the sync reads the organiser's whole Drive.
- A file found only through a name neither of them saved is stored hidden and never shared.
- Every room is made by `room_creation::make_event()`. Whoever asks is the organiser. On the activity page the event id is the
  same at every try, so a retry finds the event of a lost answer; the add form has no activity id yet and cannot.
- A form changes the room, the organiser or the filter only when the value differs from the one it was opened with
  (`creator::unchanged()`, asked by the form's check and by the save): the room may have been created since. What the organiser
  alone decides is asked again under the lock.
- A 404 is about the account that asked: files older than `googlemeet.organisersince` are never taken for deleted.
- The meeting rules act on the organiser's room and account: only `creator::may_change_source()` changes one, only an
  activity that holds the Calendar event of its room has them, and `found`/`written` in `googlemeet_rules` are what puts the
  room back: record before sending, restore on a refusal. A rule's status is read from Google after the write, never
  assumed. No lock of its rows is ever held while Google is asked, and one room has the rules of one activity.
- A room is closed only while `meeting_guests::may_close()` says the people of the activity are guests of its event: people
  first, then the door; the other way round when it is taken back. A cause that opens it leaves the choice (`held`).
- A row of `googlemeet_guests` is made only for an address the read before the write did not have, and goes only after a read
  shows it gone: it is what tells the plugin's guests from a person's. No deletion path deletes one by itself.
- `meeting_people` fails closed: a restriction core does not turn into a list gives a reason, never a wrong list.
- An activity for a group (`googlemeet.groupid`): who may enter is `group_fence::allows()`, who takes part is `only_members()`,
  never one for the other. Core asks the first through `googlemeet_cm_info_dynamic()`; whatever lists or writes to people asks
  itself, never through `is_user_visible()`, which answers yes while access restrictions are off for the site.
- Who may sync or organise is `creator::may_sync()`, never `syncgoogledrive` alone: a non-editing teacher holds the room of
  their group. What a save may do with the group and the room is `group_choice::denied()`, asked again under the lock.
- Core draws a page of its own for a refusal (`/cms/<id>/restricted`) and reads the description from the database there:
  `hook_callbacks` puts the reason in its place, since teachers paste the address of the room in it.
- The activities of a set share `googlemeet.groupset` in one course: `group_set` alone says which they are, and nothing assumes one
  activity per group. `group_activities` makes them from an allow-list (`COPIED`, `OWN`, `LEFT`): a new column of `googlemeet` goes in one.
- `group_changes` gives one change at a time, never "the same as this one": a difference may be a colleague's choice. A new setting goes in
  its `COLUMNS` or `NOT_GIVEN`. A schedule is written by `schedule::save_edited()` or `rewrite()` only: their writers delete what they are not given.
- A restore gives a set a new key (`group_set::restored_key()`), or a second copy would join the first; the recycle bin keeps it.
- Core asks a course criterion of everybody, also for an activity they cannot enter: `group_criteria` says it, and changes nothing.
- Meeting rules are stored for an activity without a room only by `meeting_rules::wait()`; whoever creates the room is told them first.
- `groupid = -1` or a deleted group is closed, never everybody. Attendance matching is not narrowed by the group.
- Observers only mark a list (`group_criteria` also tells who is at the page); who changes what decides the list marks it, and nobody asks Google in a page or a save.
- Every change of a Calendar event carries `calendar_sync::SILENT`, or Google e-mails the guests outside its calendar.
- `source = manual` is written only by `classes/local/recording_link.php`, for the organiser's own Google account in
  their own login: like Meet's record it vouches for the file (texts read, file shared), so a restore never keeps it.
- The sync restores only what the sync trashed (`trashreason = sync`); a purged recording stays as an
  emptied row (`trashreason = purged`), or the next sync would import its file again.
- "Anyone with the link" is given only to recordings students can see and taken back only when
  `timeshared` says the plugin gave it: sharing a person gave is not the plugin's to remove.
- `placement = extra` is never a class: every count, completion rule, list and practice query filters it.
- Gemini notes reach a student only with `notesreviewed` set while `requireaireview` is on, on every
  output that carries them.
- Session days and times are read in `googlemeet.timezone`, never the viewer's or the editor's timezone.
- A session that is over is history: an edit, a reset or a restore keeps its row, and one inserted already past enters
  closed for autosync and attendance, or every edit would re-open a term of alerts.
- Meet tells an id and a name, never an e-mail. Who a Google account is comes only from `classes/local/google_accounts.php`, which takes
  what a person proved by signing in with it, never a typed value: somebody would type a colleague's and take their presence.
- Google's answer on accounts.php waits in the session and is stored only by the person's own confirmation (core's login teaches an
  account by itself, `google_account_observer`). Its token never enters the session: core names a session token by the service
  alone, so the Drive token of a teacher would answer for the person.
- A new account changes only rows nobody was matched to, through `service::match()`, and never asks for a new read.
- `googlemeet_attendance.spans` is written and read only by `classes/local/attendance/passes.php`, in seconds from the row's
  `timejoined`: whatever moves one moves both. NULL is "not known", never "was not there". `isstaff` is who ran the class when it was
  read; never replace it with today's roles. The age of the passes is counted from `timecreated`, which no reset or restore moves.
- A class already read is read again on its own only to fill what it lacks (`service::complete()`): it matches nobody anew. A read
  that finds fewer meetings than before in an old class is not stored: Google deletes them one by one after 30 days.
- An erasure leaves a mark (`provider::TEXT_ERASED`, `service::MATCH_ERASED`): whoever writes a transcript, notes or an
  attendance row asks `erased_texts` or the matcher first, or the next read of Google brings the person back. A new row
  of a file takes the mark any row of it has (`recordings::row_from_file()`), one deleted for good included.
- `classes/local/http.php` makes every outbound client of the plugin's own (certificate, https, time and size limits).
- `classes/local/class_recordings.php` is the one answer to "is this a class students can see".
- "Was this student present in this class?" is asked of `classes/local/attendance/presence.php` alone. A class not read, or before the
  student was here, is never an absence.
- The participation page is made of `participation/facts.php`, which leaves out once the people a viewer may not see; a column or a
  filter somebody may not have is not in their `table`, so that nobody can sort, count, search or download by it. The page needs no script.
- The activity declares FEATURE_GROUPS/GROUPINGS false: `cm->groupmode` is always 0, so group fences
  read the COURSE group mode (`report_builder::is_fenced()`).
- `install.xml` must never declare `DEFAULT=""` on a `char NOT NULL` column: XMLDB prints a
  debugging message on install, and moodle-plugin-ci's `phpunit --install` aborts on it.
- `gemini_client.php` streams the File API upload through core `\curl::put()` turned into a POST
  (`CURLOPT_CUSTOMREQUEST`), so core applies the proxy, `curlsecurityblockedhosts` and DNS pinning;
  `CURLOPT_FOLLOWLOCATION` stays off (core's emulated redirect would replay the API key). The upload
  URL comes from Google's response header: `is_trusted_upload_url()` (https, exactly
  generativelanguage.googleapis.com, `/upload/` path) must keep guarding it.
- Cron acts as the activity's creator (`classes/local/impersonation.php`): it impersonates the
  teacher to use their Google refresh token. Restore `$USER`/`$SESSION` in a `finally`.
- AI output, transcripts and recording names are untrusted text; templates triple-stash some of
  them only after `format_text()` in PHP. Keep that pairing when moving code.
- `calendar_sync::deletion_context()` classifies a deletion from the call stack; on 5.2+ core
  deletes modules through `core_courseformat\local\cmactions::delete()`, not
  `course_delete_module()`, so that check must name the 5.2+ frames too.
- No `.stylelintrc.json` in this repo: stylelint takes the nearest config, so a plugin-level file
  replaces Moodle's whole ruleset and the CSS gate silently checks nothing.
- Students never see unreviewed AI content (`classes/local/ai_review.php`); every WS that
  returns analysis text must apply `ai_review::is_visible_to_user()` AND the recording's
  `visible` flag.

## Texts

- A form help or setting description follows the fleet's help shape, in `en` and `pt_br`
  (`tests/help_texts_test.php`), and is changed in the same commit as the behaviour it describes.
- Every `googlemeet/<name>` setting is read by code and named in the README (same test file).
- en says "organiser", "session" on the teacher's side and "class" for a recorded one, and "class" for both in the participation; pt_br says "aula",
  "gravação", "organizador", "Google Agenda", "análise de IA" and "questões", and keeps "sessão" for a login.

## Testing notes

- `tests/generator/lib.php` creates activities, events and recordings; Behat configures an
  offline Google issuer (`tests/behat/behat_mod_googlemeet.php`) so the recordings list renders
  without network.
- `tests/fixtures/` holds the test doubles (Meet REST source, OAuth/Drive fakes, testable
  clients); one class per file, `require_once`d by the test that uses it.
- Two inherited Mustache lint messages are baselined in `.mustachelintbaseline` (Ionic `*ngIf`
  in the app template; `aria-controls` pointing into the parent template).

## When in doubt

Follow the patterns in existing files.
