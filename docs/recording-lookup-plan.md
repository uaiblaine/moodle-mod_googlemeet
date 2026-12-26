# Recording lookup: from name search to Meet records, Calendar links and manual linking

Status: PROPOSED (2026-10-21). M0 done (results in §2.1), M1 done (§3.2), M2 done (§3.9), M8
done (§3.10), M11, M11b and M12 done (§3.14), M4 done, M5 done (§4), M7 built and not yet tried with Google (§3.8.1), M9 started (UX findings F1
and F4 fixed), M10a built and not yet tried with Google (§3.12.1); M3, M6, M10b to M10d and M13 not started.
Owner requirements of 2026-10-21 in §3.7 and §3.8. Owner decisions D1-D8 at the end.

## 1. Problem

The Drive sync ([classes/client.php](../classes/client.php) `syncrecordings()`) finds a
recording only by **folder and file name**:

- folder `name = "Meet Recordings" or name contains "Registros de reuniones"`, else the whole Drive;
- `video/mp4`, `"me" in owners`, not trashed, name containing the meeting code, the activity name
  or `recordingfilter`;
- `filter_recordings_for_activity()` keeps a new file whose name contains the filter or the code,
  **starts with** the activity name, or has the name followed by `(` or `-`.

What the owner sees on a real account (2026-10-20): the folder is **"Google Meet"**, and files are
named `Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00 - Recording` (`<event title> - <local date
time zone> - Recording`). The meeting code is no longer in the name.

Consequences in today's code:

1. The folder query finds nothing, so the search runs over the whole Drive (no folder fence).
2. Only the activity name ties a file to the activity. "Starts with the name" also matches a
   different activity whose name extends it (`Bate-papo Moodle` vs `Bate-papo Moodle 2`), and
   renaming the activity, or editing the event title in Calendar, stops the match.
3. The sync **trashes every row missing from the search result**
   ([classes/local/recordings.php](../classes/local/recordings.php) `sync_recordings()`). Any change
   in how a search finds files turns into recordings moved to the trash, which is why the lookup
   cannot simply be swapped. A manually linked file would be trashed on the next sync.
4. `find_transcript_for_recording()` looks for `text/plain`, VTT or SubRip files, but Meet saves
   transcripts as **Google Docs**: it can only find files nobody produces automatically.
5. `find_notes_for_recording()` lists up to 1,000 Docs of the whole Drive per sync and picks one by
   name prefix and a ±36 h window.
6. The session window plays no part. A recording made before the scheduled time is imported if its
   name matches, and so is any other recording with a matching name.

## 2. What the documentation says (checked 2026-10-21)

| Claim | Status | Source |
|---|---|---|
| Recordings go to the organiser's My Drive, folder **"Google Meet"**, one sub-folder per meeting; the old "Meet Recordings" is renamed **"Legacy Meet Recordings"** and moved inside it (rollout from July 2026) | CONFIRMED | [Meet help 9308681](https://support.google.com/meet/answer/9308681); Workspace Updates, 2026-07-22, "Google Meet now organizes your meeting notes, transcripts and recordings in your Google Drive" (Google tells admins to audit scripts that depend on folder names or ids) |
| Recurring-meeting instances share one sub-folder; attendees with access get shortcuts in their own "Google Meet" folder | CONFIRMED (Workspace Updates post, from a search summary; the page itself was not reachable through the proxy) | as above |
| The recording is linked to the Calendar event | CONFIRMED, **only when the recording starts at the scheduled meeting time**; otherwise the link goes by e-mail to the organiser and to whoever started it | [Meet help 9308681](https://support.google.com/meet/answer/9308681) |
| Transcripts and Gemini notes are attached to the Calendar event | NOT DOCUMENTED; M0 **observed** the Gemini notes Doc attached (§2.1) | — |
| `events.attachments[]` carries `fileId` (the Drive Files id), `fileUrl`, `title`, `mimeType`, `iconLink`; `supportsAttachments` is needed only to **modify** attachments | CONFIRMED | [Calendar Events reference](https://developers.google.com/workspace/calendar/api/v3/reference/events) |
| `events.get` returns the attachments Meet adds | NOT DOCUMENTED; M0 **observed** it (§2.1) | — |
| `conferenceData.conferenceId` of a `hangoutsMeet` conference is the meeting code (`aaa-bbbb-ccc`) | CONFIRMED | Calendar Events reference |
| File name pattern `<title> - <date time zone> - Recording`, and the Transcript and Notes suffixes | NOT DOCUMENTED anywhere official; M0 observed a localised notes suffix and an English recording suffix (§2.1) | — |
| Meet REST v2 `conferenceRecords.list` filters on `space.meeting_code`, `space.name`, `start_time`, `end_time` | CONFIRMED | [conferenceRecords.list](https://developers.google.com/workspace/meet/api/reference/rest/v2/conferenceRecords/list) |
| `conferenceRecords.recordings`: `state` (`STARTED`, `ENDED`, `FILE_GENERATED`), `startTime`, `endTime`, `driveDestination.file` (Drive id of the MP4), `driveDestination.exportUri` | CONFIRMED | [recordings resource](https://developers.google.com/workspace/meet/api/reference/rest/v2/conferenceRecords.recordings) |
| `conferenceRecords.transcripts`: same states, `docsDestination` (the transcript Google Doc) | CONFIRMED | [transcripts resource](https://developers.google.com/workspace/meet/api/reference/rest/v2/conferenceRecords.transcripts) |
| `conferenceRecords.smartNotes` (Gemini notes): `get`/`list`, `FILE_GENERATED`, `docsDestination` | CONFIRMED to exist; GA vs Developer Preview NOT FOUND (M0 checks it answers) | [smartNotes.list](https://developers.google.com/workspace/meet/api/reference/rest/v2/conferenceRecords.smartNotes/list) |
| These Meet calls need `meetings.space.readonly` or `meetings.space.created` (both **Sensitive**: app verification) | CONFIRMED | [Meet auth guide](https://developers.google.com/workspace/meet/api/guides/authenticate-authorize) |
| A meeting code can be reused by a different space after it expires (about 365 days after last use): do not match on the code alone | CONFIRMED | [Meet spaces guide](https://developers.google.com/workspace/meet/api/guides/meeting-spaces) |
| Retention of conference records | NOT DOCUMENTED (transcript entries: 30 days) | [Meet API overview](https://developers.google.com/workspace/meet/api/guides/overview) |
| Any API that returns "the recording of this Calendar event" directly | NOT FOUND: the documented chain is meeting code → `conferenceRecords.list` → `recordings`/`transcripts`/`smartNotes` | — |
| Google Picker with `drive.file` grants access to the picked file, and can be fenced by folder and type | Partly (overview only) | [Picker overview](https://developers.google.com/workspace/drive/picker/guides/overview) |

What this changes in the owner's proposal:

- **Calendar is a good source, not a sufficient one.** It is documented for the recording only, and
  only when the recording starts on schedule: the case raised earlier (recording before the
  scheduled time) is exactly the one Calendar may **not** cover (M0 saw a recording 54 minutes
  early still attached, §2.1; the limit is unknown).
- **The Meet REST API is the documented, name-independent source** (recording, transcript and
  notes by Drive id, with start and end times to tie each one to a session). The plugin already
  calls it for attendance ([classes/local/attendance/meet_api_source.php](../classes/local/attendance/meet_api_source.php)
  `list_conferences()`), but asks for its scope only while attendance is enabled.
- The plugin already holds the full `drive` scope, so reading any file the lookup returns needs no
  new Drive scope.

### 2.1 M0 results (2026-10-21)

One run of `cli/probe_recording_sources.php` on the owner's staging site (Moodle 5.2), activity
"Bate-papo Moodle", single (non-recurring) event, organiser account in a pt-BR Google Workspace
with the Meet scope granted. One sample: read each line as "seen once", not as Google's rule.

| Question | Observed |
|---|---|
| Does `events.get` return what Meet attached? | **Yes**: 2 attachments, the MP4 and the Gemini notes Doc, both with `fileId` |
| Is a recording made before the scheduled time attached to the event? | **Yes, in this case**: session 18:00-19:00, conference 17:06-17:08 (54 min early), still attached. The help page's "only when it starts at the scheduled time" is looser than it reads, but its limit is unknown |
| Calendar attachment titles | Video: the file name. Notes: **"Anotações do Gemini"** (localised, not the file name) |
| Meet API for the same conference | `recordings` FILE_GENERATED → the same MP4 id; `smartNotes` FILE_GENERATED → the notes Doc; **`transcripts` FILE_GENERATED → the same notes Doc** |
| `smartNotes` endpoint | Answered (available on this account; GA status still not documented) |
| Folder | `Meu Drive / Google Meet / Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00`, named after the title and the **first** conference: run 2 shows the next day's notes in the same sub-folder, so it is per meeting (Calendar event or Meet space), not per conference |
| File names | `Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00 - Recording` (English suffix in a pt-BR account) and `Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00 - Anotações do Gemini` (localised suffix) |
| Timing | Conference ended 17:08; notes Doc created 17:11, MP4 created 17:14 |
| Today's name search | Found the MP4 (name starts with the activity name), searching the whole Drive since no "Meet Recordings" folder exists |
| Stored rows | **0**, about 11 h after the session ended: the sync had not imported a file the name search finds. Cause not established (autosync off for the activity, cron, or a failed attempt): read `googlemeet_events.autosynced/syncattempts/nextsyncattempt` and `googlemeet_sync_log` for activity 1 |

Run 2 (2026-10-21 11:37, same activity after the owner moved its schedule to daily 10:45-11:00):

| Question | Observed |
|---|---|
| Calendar event after the schedule edit | Still a **single event on 2026-10-20 18:00**: the edit (the one that hit the `question_get_default_category()` error) did not reach Google Calendar |
| Calendar attachments of a single event used on two days | **3 attachments on the one event**: the 20/10 MP4 and notes and the 21/10 notes. Meet attaches every conference of the link to the same event, so a Calendar attachment says nothing about which session it belongs to: the session comes from the file's (or Meet's) times |
| Meet API | Both conferences listed; 21/10 10:57-11:08 overlaps the 10:45-11:00 session (a `main` that runs 8 min past the end, §3.7) |
| Recording file delay | 21/10 recording `ENDED` at 11:08 and still **no file 29 min later** (20/10: 6 min). The sync must keep `ENDED` recordings pending, not give up |
| Auto-sync | `autosynchours` 4, both sessions due, 0 attempts, no sync log row; the `process_autosync` scheduled task shows **last run 2026-10-20 17:12, next run 17:15**, 18 h before the probe: the task has not run since. That, not the plugin's selection query, is why the activity "never synced" |

Run 3 (2026-10-21 12:39, after the owner ran `process_autosync` by hand at 11:39):

| Question | Observed |
|---|---|
| Manual task run | Imported the 20/10 MP4 (row #1, found by the name search), wrote `lastsync`, logged `auto success`, and **closed session #15** |
| Cron afterwards | `process_autosync` still shows **next run 11:45** an hour later: cron is not running it (the manual run got the task lock, so no hung run holds it). Probably the whole cron, not this task |
| Recording file delay | 21/10 recording ended 11:08, MP4 created **11:46** (38 min); the Meet API had it `ENDED` until then |
| Calendar | 4 attachments on the single 20/10 event (both days' MP4 and notes) |

Run 4 (2026-10-21 14:36, M2 installed, `autosynchours` set to 1, the settings saved again):

| Question | Observed |
|---|---|
| M2 import | Row #2: `source` meetapi, `sessionid` 29, `recordingstart`/`recordingend` 10:57:42-11:08:30, `conferencerecord`, notes and transcript doc ids; session #29 closed as success by autosync |
| Calendar after the save | The questionlib fix let the edit finish: a `calupdate success` row, and the event is now **recurring** (instances `..._20261020T134500Z`, `..._20261021T134500Z`) |
| Calendar attachments of a recurring event | **Every instance carries the same 4 attachments** (both days' MP4 and notes): Meet attaches artifacts to the series, not to the occurrence. A Calendar attachment never identifies a session |
| Manual sync button | The owner did not find it on the activity page (the panel sits under the recordings list and shows the button only to a user linked to the organiser's Google account; to be checked) |

Consequence for M3: the Calendar source adds nothing the Meet API does not give, and cannot place a
file in a session. It is reduced to a fallback for sites without the Meet scope, placing files by
their Drive times like the name search.

What this changes:

- **Autosync closes a session on the wrong fact.** `process_autosync::classify_outcome()` returns
  `success` when the sync inserted, updated or restored *anything* in the activity, and closes every
  due session of it. Run 3 closed session #15 (20/10 10:45-11:00) with a recording made at 17:06,
  outside that session. With the locator (M2) a session closes only when a recording assigned to
  *that* session is stored; a session whose Meet recording is still `ENDED` stays open for retry.
- **Watch the task itself.** `admin_status.php` should flag `process_autosync` (and the Calendar
  adhoc tasks) when its last run is older than an hour: the activity list said "never synced"
  without saying the task had stopped.
- **The transcript is not a separate file here.** Meet points `transcripts` at the Gemini notes Doc,
  which carries the transcript itself (as a tab of that Doc, to be confirmed). §1.4 stands
  (looking for `.txt`/`.vtt` finds nothing) and the fix is no longer "export the transcript Doc"
  but "read the transcript part of the notes Doc". Whether Drive `files.export` returns every tab
  or only the first is an open question for M2 (the Docs API `documents.get` with
  `includeTabsContent=true` returns them separately).
- **Calendar is stronger than documented**: a working source even without the Meet scope, early
  recording included. It stays second because its time limit and its behaviour for recurring
  series are unknown.
- **D5 is answered by the data**: Calendar titles are localised ("Anotações do Gemini"), so title
  matching would need one pattern per language. Take the kind from the Meet API when it answers;
  without it, from the MIME type (MP4 = recording, Google Doc = notes, including the transcript).
- Follow-up probe before M3: a **recurring** activity with at least two recorded sessions (does
  each instance carry its own attachments, does the series share one sub-folder).

## 3. Target design

### 3.1 One locator, several sources, one decision rule

New `classes/local/recording_locator.php` returns **candidates** per session (`googlemeet_events`
row): `{driveid, kind (video|transcript|notes), source, sessionid, conferencerecord, starttime}`.
Sources run in this order, each one optional:

1. **Meet API** (`meetapi`), when the organiser granted the Meet scope:
   `conferenceRecords.list` with `space.meeting_code = <code from googlemeet.url>` and
   `start_time` within `[session start − window before, session end + window after]`; then
   `recordings.list`, `transcripts.list`, `smartNotes.list` of each record, keeping
   `FILE_GENERATED`. The time filter is what makes code reuse harmless and what ties a recording
   made before the scheduled time to its session.
2. **Calendar event** (`calendar`): `events.instances` of the series
   (`calendar_sync::series_id()`) between `timeMin`/`timeMax` of the session, or `events.get` of a
   single event; every attachment with `mimeType = video/mp4` is a video candidate, every Google
   Doc attachment a transcript or notes candidate (classification: D5).
3. **Legacy name search** (`drivesearch`), fallback only: today's query, tightened (name must be
   followed by ` - ` or ` (`, `createdTime` inside the session window, no folder clause since the
   folders now nest per meeting).

Each candidate is then confirmed with Drive `files.get` (owner is the organiser, not trashed,
`videoMediaMetadata` present for a video, `webViewLink`), so no source is trusted for anything but
the id.

### 3.2 Trash only on a recorded fact

`recordings::sync_recordings()` stops trashing rows "missing from the search". A row goes to the
trash only when `files.get` of its own `recordingid` answers 404 or `trashed = true`. This is the
fleet rule "decide on the recorded fact": the file's state, not whether a search happened to list
it. It also makes every later change of source safe, and manual links durable.

### 3.3 Manual linking ("the automatic lookup did not find it")

For the organiser, on each past session without a recording and in the recordings toolbar:
**Link a recording from Drive**. A modal lists the organiser's own Drive videos (Drive API,
server side, existing scope), newest first, prefiltered to ±2 days of the chosen session, with a
search box and a "paste the Drive link" field. Choosing one validates it with `files.get` and
inserts the row with `source = manual` and the session id. A linked row can be unlinked (row
removed, Drive untouched).

Why not the alternatives:

- **Google Picker**: needs a browser API key and project number, and hands the teacher's access
  token to the page. It is the right tool only if the plugin later drops the full `drive` scope for
  `drive.file` (D1).
- **Moodle file picker with repository_googledocs**: copies or references the file into Moodle file
  storage, which is not what a recording row is (a Drive id played from Drive).

### 3.4 Schema (first `db/upgrade.php`)

`googlemeet_recordings` gains:

| Field | Type | Purpose |
|---|---|---|
| `source` | char(16) NOT NULL DEFAULT 'drivesearch' | `meetapi`, `calendar`, `drivesearch`, `manual` |
| `sessionid` | int(10) NULL, FK `googlemeet_events.id` | the session the recording belongs to (not `eventid`: on `googlemeet` that name already holds the Google Calendar event id) |
| `conferencerecord` | char(255) NULL | `conferenceRecords/{id}` when found through the Meet API |
| `timelinked` | int(10) NOT NULL DEFAULT 0 | when a manual link was made |
| `recordingstart`, `recordingend` | int(10) NOT NULL DEFAULT 0 | what was actually recorded (Meet `startTime`/`endTime`; 0 when only Drive knows the file) |
| `placement` | char(8) NOT NULL DEFAULT 'main' | `main` or `extra` (§3.7) |
| `placementmanual` | int(1) NOT NULL DEFAULT 0 | 1 when a teacher set the placement, so the sync never recomputes it |

`install.xml` and `db/upgrade.php` in the same commit; step `2026042001`. Backup and restore carry
the new fields (`sessionid` remapped through the events mapping). No user-linked data: privacy is
unchanged; the link and unlink events carry the user in the log store as every event does.

### 3.5 Web services (`classes/external/`, `ajax => true`)

| Function | Does (built as M5, §4) |
|---|---|
| `mod_googlemeet_search_drive_videos` | lists the organiser's Drive videos for a session window and a query (read) |
| `mod_googlemeet_link_recording` | validates a Drive id or link and inserts a `manual` row (write, event `recording_linked`) |
| `mod_googlemeet_unlink_recording` | removes a `manual` row (write, event `recording_unlinked`) |

Each: `validate_context()` from the cmid, `require_capability('mod/googlemeet:syncgoogledrive')`,
`sync_manager::require_creator_account()` (D3), guest rejection, returns as an allowlist; the
Drive id is checked against the organiser's ownership, never trusted from the client.

### 3.6 Settings

| Setting | Default | Note |
|---|---|---|
| `googlemeet/recordingsources` (multicheckbox) | Meet API, Calendar, name search | D2 decides whether name search stays on |
| `googlemeet/sessionwindowbefore` (minutes) | 60 | how early a conference may start and still belong to a session |
| `googlemeet/sessionwindowafter` (minutes) | 180 | how late it may end |
| Activity override of both windows | empty = site value | owner requirement §3.7; validated against the caps there |
| `googlemeet/extraminutes` (minutes) | 2 | a recording shorter than this is an extra (§3.7) |
| Meet scope request | when attendance **or** the `meetapi` source is on | `scope::site_enabled()` widens; the existing relink notice covers teachers who must grant it again |

### 3.7 Main recordings and extras (owner requirement, 2026-10-21)

The owner expects several recordings per meeting, inside and outside the schedule: automatic
recording, a participant who opens the wrong meeting link, a camera left on. Each recording gets a
**placement**:

- **main**: its recorded span overlaps the scheduled session and it is at least `extraminutes` long;
- **extra**: everything else the window accepted (before or after the schedule, too short), and any
  recording a teacher demotes. A recording that runs far past the end (more than the window after)
  keeps `main` but is flagged "runs N min past the end".

Signals worth showing beside an extra or a flagged main (no decision is taken on them):
recording continues after every participant but the organiser left (Meet `participantSessions`,
already read for attendance); an empty or very short transcript.

Limits that bound the settings: Google stops a recording at **8 hours** (Meet help, read through a
search snippet only), and a meeting lasts at most **24 hours** (Workspace comparison page, not
verified). So `window before + session + window after` is capped at 24 h in the form and the admin
setting, and a session longer than 8 h expects several main recordings.

Interface: the session row shows the scheduled span and each recorded span on one time bar
(started, finished, duration). Main recordings play as today; extras sit below in a collapsed,
smaller "Other videos of this meeting" list with their span. A teacher can promote or demote one
(`placementmanual = 1`). Extras are hidden from students by default (D6).

### 3.8 Meeting rules per activity (owner requirement, 2026-10-21)

A form section "Meeting rules" applied to the Meet space of the activity with Meet REST
`spaces.patch` under scope **`meetings.space.settings` (non-sensitive)**, explicit `updateMask` per
field. What the documentation says (research 2026-10-21):

| Rule | SpaceConfig field | Status for a Calendar-created meeting |
|---|---|---|
| Record automatically | `artifactConfig.recordingConfig.autoRecordingGeneration` | GA (2025-04-29); the guide says auto artifacts work for meetings created from Calendar |
| Transcribe automatically | `artifactConfig.transcriptionConfig.autoTranscriptionGeneration` | same |
| Take notes with Gemini automatically | `artifactConfig.smartNotesConfig.autoSmartNotesGeneration` | same; needs a Gemini licence |
| Who can join without knocking | `accessType` OPEN / TRUSTED / RESTRICTED | GA field; not documented for spaces other apps created: probe first |
| Host management | `moderation`, `moderationRestrictions` (chat, reactions, present, join as viewer) | GA (2025-04-29); same doubt |
| Attendance report | `attendanceReportGenerationType` | not documented for Calendar spaces: probe first |

Two facts the owner's wording does not match:

- "Automatic" starts **when someone with the privilege to record joins** (the organiser, a host or
  co-host), not when any participant joins. A student alone in the room does not start a
  recording. That also limits the wrong-link case: `accessType = RESTRICTED` (only invitees enter
  without knocking) is the rule that addresses it.
- Only the **organiser** may set these, so the patch runs with the organiser's token, as the
  Calendar sync already does, and fails silently for anyone else (documented risk): the result of
  each patch is written to the sync log and shown in `admin_status.php`.

Recording and Gemini depend on the Workspace edition and licences, which the API pages do not
list: the form shows the rules, and a failed patch says which rule Google refused.

#### 3.8.1 M7 design (2026-12-24, before the probe's answer; D15-D18 accepted by the owner the same day)

What the documentation says now (read 2026-12-24; it replaces the doubts of the table above):

- Scope `meetings.space.settings` is GA since 2025-02-07 for exactly this: "set up auto-artifacts for meetings created
  by other apps including Google Calendar" (release notes). It is non-sensitive, so the site's app needs no
  verification for it, and it covers "the settings for all of your Google Meet calls" of the person who grants it.
- `spaces.get` answers with `meetings.space.readonly`, which teachers already granted, and takes the meeting code.
  `spaces.patch` needs the new scope and the room's own name (`spaces/{space}`), so a write is a read and a patch. Without
  an `updateMask` it writes every field sent; with `*` it also deletes the ones left out: always send the mask.
- Only the organiser sets the automatic artifacts, not a co-host. Each starts when somebody allowed to record,
  transcribe or take notes joins; "Even if these features are enabled, they won't start until the host or co-host
  joins the meeting on web" (Meet help 9308681).
- Not stated: whether `accessType` and `moderation` can be written in a room created by Calendar, what the API answers
  when the edition or the licence does not allow a rule, and how a setting goes back to the organisation's default.
- `cli/probe_meeting_rules.php` (built) reads what comes back today for the rooms of a site, with the permission
  teachers already gave. It writes nothing.

Design:

1. **Three rules** in a form section "Meeting rules": record, transcribe and take notes with Gemini automatically. Each
   is a select: "Do not change" (default), "On", "Off". The help says that they start when the organiser or a co-host
   joins on the web, and that Google may refuse one the organisation's edition does not include.
2. **Not the access.** "Only invited people" without guests in the Calendar event makes every student knock, and the guest
   list is M10. The access rule goes with it (D17).
3. **Whose decision.** The rules act on the organiser's own room and record people in the organiser's name: only the
   organiser or `moodle/site:config` changes them, as with the room address and the recording filter
   (`creator::may_change_source()`), on every door (form, restore, duplicate, web service).
4. **Whose room.** They are offered while the activity holds the Calendar event of its room (`eventid`). A copy keeps the
   address and not the event, so it neither shows nor applies them. An address typed by hand can still lead two
   activities to one room: the first with rules keeps them, and the other says where they are. Only activities of the
   same organiser count, since Google takes a rule from nobody else.
5. **When.** An adhoc task as the organiser, queued by a save that changes a rule, by a change of room or organiser, and by
   the organiser granting the permission. It reads the room, patches only the fields that differ, one request per rule, so
   that a refused one does not take the others with it, and reads the room again: the stored state is what Google shows.
   A rule in force is not sent again. One that is not is, when the form is saved again or the organiser logs in to Google.
6. **Undoing.** The first write of a rule keeps the value found before it; "Do not change" writes that value back once,
   unless the room no longer has what the plugin wrote (somebody changed it in Google). Another room, another
   organiser and the deletion of the activity, a course's included, do the same with the account of then, also after the
   organiser left the course. What is sent is recorded before it is sent and taken back when Google refuses it, so a
   second choice that fails never hides the first. A lock per room orders what is taken back and what is written; an
   activity that comes back before its old room was undone takes over the value found first, unless a person had changed
   the room in between. A room that cannot be put
   back (no permission any more, a refusal) is named in the sync status: nothing tries again by itself.
7. **Permission.** Site setting `meetingrules`, off by default (D16). Only while it is on is the new scope requested, and
   only the organiser of an activity with a rule sees the notice to link the account again. Google lets a person untick a
   permission, so a 403 for lack of it marks it as missing, as with the attendance.
8. **What is stored.** Per rule: the choice, the value found before, the last state (applied, refused, no permission,
   waiting) and when. Refusals go to the sync log (a kind of its own), the activity page of who can change them, and the
   sync status page.
9. **Backup.** The choices travel; the values found before and the states do not. A restore stores them only for an activity
   that gets its Calendar event back, which only the recycle bin gives: any other copy has no rules (point 4).

Owner's test of the writes, with no plugin code, on one test room created by the plugin (Google's API Explorer, signed in as
the organiser): `spaces.get` with `spaces/<code>`; `spaces.patch` on the name it returned with
`updateMask=config.artifactConfig.recordingConfig.autoRecordingGeneration` and the value `ON`; read again and look at the
Calendar event ("Video call options"); patch once more with the same mask and an empty `config`, read again (does it go
back to the default?); the same for transcription and notes.

### 3.9 M2 implementation spec (owner go-ahead 2026-10-21: D1 yes, D2 and D4 as recommended)

Scope of M2: the Meet API source, the session-aware decision of autosync, the schema for M2-M8,
the window settings. Calendar source (M3), name-search tightening (M4), manual linking (M5),
placement logic and UI (M8) and meeting rules (M7) stay out, but their columns are created now so
the fork has one upgrade step for the series.

1. **Schema**, one step `2026042001` (first `db/upgrade.php`; `install.xml` in the same commit;
   `version.php` 2026042001):
   - `googlemeet_recordings`: `source` char(16) NOT NULL DEFAULT 'drivesearch'; `sessionid` int(10)
     NULL (FK `googlemeet_events.id`, index); `conferencerecord` char(255) NULL; `recordingstart`,
     `recordingend` int(10) NOT NULL DEFAULT 0; `placement` char(8) NOT NULL DEFAULT 'main';
     `placementmanual` int(1) NOT NULL DEFAULT 0; `timelinked` int(10) NOT NULL DEFAULT 0.
   - `googlemeet`: `sessionwindowbefore`, `sessionwindowafter` int(10) NULL (minutes; NULL = site value).
   - Backup/restore carry every new field; `sessionid` through the existing `googlemeet_event` mapping
     (0/NULL when the event was not restored).
2. **Settings**: `googlemeet/recordingsources` (`admin_setting_configmulticheckbox`: `meetapi`,
   `drivesearch`; `calendar` added in M3; default both), `googlemeet/sessionwindowbefore` 60,
   `googlemeet/sessionwindowafter` 180 (minutes, each between 0 and 720, so the two margins together
   stay within the 24 h a Meet meeting can last). Activity form: the two overrides in the sync
   settings section, empty = site value, same bounds.
3. **Scope (D1)**: a new `scope::requested()` (attendance enabled OR `meetapi` in
   `recordingsources`) decides whether `client::get_scopes()` asks for `meetings.space.readonly` and
   whether `after_login()` records the grant. `scope::site_enabled()` keeps meaning "attendance is
   on" for the attendance pages and tasks. The existing relink notice must also show for a teacher
   whose grant predates the Meet source being on (re-read its condition).
4. **`classes/local/recording_locator.php`**: `locate(stdClass $googlemeet, array $sessions, int $now): array`
   returns `['candidates' => [...], 'pending' => [sessionid => true]]`. With the Meet source on and
   the scope granted: `meet_api_source::list_conferences(code, first start − before, now)`, then
   `list_artifacts()` for recordings, transcripts, smartnotes. A recording `FILE_GENERATED` becomes a
   candidate `{driveid, source 'meetapi', sessionid, conferencerecord, recordingstart, recordingend,
   notesdocid (smartnotes of the same conference), transcriptdocid}`; one `STARTED`/`ENDED` marks
   its session pending. `sessionid` from `recording_probe::assign_session()` moved to the locator
   (the probe calls the locator's copy). A recording outside every window is not a candidate (M8
   decides extras). A scope or API error is reported, never thrown, so the name search still runs.
5. **Sync pipeline** (`client::syncrecordings()`): Meet candidates are confirmed with Drive
   `filemetadata` (fields of today's list query plus `trashed`, `owners`); a trashed or foreign-owned
   file is dropped. They are merged with the name-search files by Drive id (Meet wins for source,
   session, times and the notes doc). Notes: the smartnotes doc when Meet gave one (no name-prefix
   search for it); transcript: the transcript doc exported as `text/plain` (often the notes doc
   itself, §2.1); Drive `.txt/.vtt/.srt` stays as a fallback. Name-search files get `sessionid` from
   their `createdTime` with the same windows. `recordings::sync_recordings()` writes the new fields on
   insert and fills `source`, `sessionid`, `conferencerecord`, `recordingstart`, `recordingend` on an
   existing row when they are empty or the incoming source is `meetapi` (never overwriting a
   `manual` row or `placementmanual`).
6. **Autosync decides per session**: `process_autosync` closes event E as success only when, after the
   sync, a non-deleted recording with `sessionid = E.id` exists; E in `pending` is a retry that does
   not consume an attempt beyond the existing cap logic; otherwise today's retry/exhausted path. The
   manual sync keeps its behaviour (it does not close events).
7. **Probe**: shows the locator's verdict per session (candidates, pending) next to the raw sources.
8. **Texts** (en/pt_br): `recordingsources`, `recordingsources_desc`, `recordingsource_meetapi`,
   `recordingsource_drivesearch`, `sessionwindowbefore(_desc)`, `sessionwindowafter(_desc)` from §5;
   the activity-form labels `sessionwindowbefore_activity`, `sessionwindowafter_activity` and their
   `_help` ("Empty: site value ({$a} min)").

Tests to add (PHPUnit, fakes for Meet and Drive): a Meet recording in the window is inserted with its
session and times; one before the session inside `before` is assigned; one outside every window is
not inserted by the locator; an `ENDED` recording keeps its session open and is not counted as
success; a success on session A does not close session B; a scope error falls back to the name
search; an existing name-search row gets its session and times from a later Meet match; notes come
from the smartnotes doc id; backup/restore keeps the new fields and remaps `sessionid`; the upgrade
step on a site with rows (defaults applied). Mutation-check each guard.

### 3.10 M8 implementation spec (2026-10-21; D6 and D8 as recommended)

M8 makes §3.7 visible. Decisions taken by default, to revisit after real use: D6 extras are hidden
from students until a teacher shows them; D8 `extraminutes` = 2.

1. **Placement rule** (pure function in `recording_locator`, unit-tested): for a row with a session
   and a recorded span (`recordingstart` > 0), `main` when the span overlaps the session's scheduled
   `[eventdate, eventdate + duration]` and lasts at least `extraminutes`, else `extra`. A row
   without a recorded span (name search, manual) keeps `main`: the rule never demotes data it
   cannot measure, so sites upgrading with only name-search rows see no change.
2. **When it runs**: on insert, and when the sync fills `recordingstart`/`sessionid` of an existing
   row; never on a row with `placementmanual = 1`. An `extra` inserted by the sync is stored with
   `visible = 0` (D6), using the existing visibility flag and its show/hide action; a row the
   teacher promotes to `main` becomes visible.
3. **Teacher override**: Actions menu items "Show as a class recording" (`recordingmakemain`) and
   "Move to other videos" (`recordingmakeextra`) through a new web service
   `mod_googlemeet_set_recording_placement` (`classes/external/`, `ajax => true`; cmid and recording
   id validated as one activity, `require_capability('mod/googlemeet:editrecording')`, guest rejected,
   sets `placement` and `placementmanual = 1`, triggers the existing `recording_updated` event),
   wired in `amd/src/recordings_table.js` like the show/hide action, `amd/build` rebuilt.
4. **List and cards**: the recordings list (both views) shows `main` rows as today; `extra` rows go
   to a collapsed `<details>` "Other videos of this meeting" (`recordingextras`, help text with the
   threshold) below the main list, smaller, not paginated with the main rows. Students see only
   visible extras; when none, the section is absent.
5. **Recorded span**: a row with a recorded span shows `recordedspan` ("Recorded 10:57–11:08 (11 min)")
   and, when it ended more than one minute after the session's scheduled end,
   `recordingrunspastend`. A slim bar (CSS only, `role="img"` with the span text as its label)
   draws the scheduled span and the recorded span on one axis from
   `min(session start, recording start)` to `max(session end, recording end)`. Bootstrap 5 classes
   only (5.2+), plugin-owned class names, colours from theme tokens with fallbacks, no inline style
   except the computed `left`/`width` percentages.
6. **Hub**: the recording hub page shows the same span line.
7. **Setting**: `googlemeet/extraminutes` (admin text, integer 0-60, default 2) with en/pt_br strings.
8. **Texts**: the §5 keys `recordedspan`, `recordingextras`, `recordingextras_help`,
   `recordingmakemain`, `recordingmakeextra`, `recordingrunspastend`, plus `extraminutes`,
   `extraminutes_desc` and the WS/event descriptions it needs.

Out of scope: the mobile app template, M5 manual linking, the sync-panel findings of
`docs/ux-review/` (M9).

Tests: placement rule cases (overlap, before the session, after it, too short, no span, manual
flag); the sync stores an extra hidden and a main visible; a row the teacher placed is never
recomputed; the WS (capability, other activity's recording rejected, guest, event); the list
context splits main and extras and hides invisible extras from students; Behat smoke: a teacher sees
"Other videos of this meeting" with a seeded extra and moves it to the class recordings.

### 3.11 Staff attendance (owner requirement, 2026-10-21)

Every course user who runs the class (the organiser included) must be on the attendance list: it
also serves as a productivity record.

Today (`classes/local/attendance/report.php`, `service.php`): the candidates are the enrolled users
with `mod/googlemeet:view`, so teachers are matched like anyone else, but the "staff" (users with
`mod/googlemeet:viewreports`) appear only when they attended, mixed with the students under the
"Student" column, and never as absent.

Target: a separate "Staff" section in each session's report and in the export, one row per staff
member (organiser first) with role, present/absent, first join, last leave, minutes, and minutes
late against the scheduled start; a per-staff summary across sessions (sessions attended, total
minutes, punctuality). The Meet participant of the organiser is a `signedinUser` like any other
(`conferenceRecords.participants`; whether the API lists hosts without exception is not documented,
measure it). Staff rows are personal data already covered by the attendance privacy provider; a
productivity view of staff is sensitive and needs its own capability (D9).

### 3.12 Restrict entry to the course's users (owner question, 2026-10-21)

What the documentation says (research 2026-10-21; some only through search snippets):

- **No per-user join token** exists: no signed URL or "join as" parameter in Meet links or the API.
- Who joins without knocking depends on the meeting's access level: **Open** (anyone with the
  link), **Trusted** (people of the organiser's Workspace, external users invited through the
  Calendar event, dial-in), **Restricted** (only invitees: Calendar guests or people a host
  invites during the meeting). Everyone else knocks and a host admits them; with "anyone with the
  link can ask to join" unticked (host setting, no API field found) they are declined.
- The plugin sets none of this today: a meeting gets the Workspace admin default or the host's
  own setting, and the Calendar event has **no guests**, so under Trusted the course's external
  students knock, and under Open anyone with the link enters. Which level "Bate-papo Moodle" has
  is measurable: Meet `spaces.get` on `spaces/{meetingCode}` returns its `config.accessType`.
- Levers the plugin has: (a) **Calendar guests**: add the enrolled users' e-mails to the event
  (`events.patch`, `sendUpdates=none`, the existing Calendar scope); invitation limit about 200
  guests (Calendar help; 1,000 for video events per another page). (b) **`accessType` RESTRICTED**
  through `spaces.patch` (scope `meetings.space.settings`, non-sensitive; documented for auto
  artifacts on Calendar meetings, not for `accessType`: test it). (c) **Space members**
  (`spaces.members`, GA 2026-09-11): members "can join without knocking"; role `COHOST` makes a
  teacher a co-host. Scope, limits, external users and Calendar-created spaces: not documented.
- What it requires of users: they must join signed in with the Google account whose e-mail the
  plugin invited, so the Moodle e-mail must be that Google account (an issue for students using
  another Gmail). Large courses pass the guest limit; enrolments and unenrolments must patch the
  guest list (event observers, an adhoc task). Guests get the event in their Google Calendar.

Owner decisions of 2026-10-21 on this section: levers (b) Restricted and (c) space members are
tested by the owner in the M10 probe; the guest sync is planned as follows.

- **Guest sync respects who may enter the activity.** Guests are the enrolled users who can reach
  the activity, filtered through its access restrictions
  (`\core_availability\info_module::filter_user_list()`), so a restriction by group or grouping
  limits the guest list. The plugin declares `FEATURE_GROUPS` false today (no group mode on the
  activity): **separate groups** as such are not supported. Supporting them means either one
  Meet per group (one Calendar event, room and recording set per group) or one shared room whose
  guest list is the union; that is a design of its own (D12), not part of the first guest sync.
- **Limits before inviting.** The organiser's limits depend on the Workspace edition (participants
  per meeting, guests per event, live streaming). No Meet or Calendar API documented so far lets a
  teacher's token read them; the Admin SDK licensing API needs an administrator. So: site settings
  for the participant limit and whether live streaming is available (defaults by edition, set by
  the admin), checked by the activity form, which shows the organiser a visual warning when the
  course's guest count passes the limit. Where an API reading the real limit exists, it replaces
  the setting (to research).
- **Above the limit: live streaming**, when the edition allows it: invitees up to the limit join
  the meeting, everyone else is offered the live stream. Whether the Calendar or Meet API can turn
  on live streaming for an event is not researched yet (Calendar UI option "Add live streaming");
  M10 researches it before any design.

Stages: **M10** probe (read `spaces.get` config and, on a test meeting, patch `accessType` and add
one member and one Calendar guest, then observe who knocks), then the activity setting "Who can
join" (§3.8 `meetingrule_access`) applied with the chosen lever and the guest sync. **M11** staff
attendance (§3.11).

#### 3.12.1 M10 design (2026-12-24, before any test with a real account; D19-D22 accepted by the owner the same day)

What Google documents now (read 2026-12-24; it settles or corrects some lines above):

- `accessType` RESTRICTED: only invitees join without knocking, "everyone else must knock". Nobody is refused by the API:
  no field unticks "anyone with the link can ask to join". Whether a Calendar guest is an "invitee", and whether
  `spaces.patch` takes `accessType` in a room Calendar created, is not documented.
- TRUSTED lets in the organisation and the "invited external users". So a guest list is useful also when Google refuses
  RESTRICTED: an external student who is a guest stops knocking.
- `spaces.members` (GA since 2026-09-11) takes only `meetings.space.created`, the scope of the rooms the app itself
  created. A room of this plugin is created by Calendar, so co-hosts through it are doubtful until tested.
- `events.patch` replaces the whole `attendees` list. The interface takes 200 guests per event; the API states no
  number. Changing guests needs only `calendar.events`, which organisers already granted.
- `sendUpdates` defaults to `externalOnly`: guests outside Google Calendar get an e-mail at each change. The plugin sends no
  `sendUpdates` today, which is harmless only because its events have no guests.
- `guestsCanSeeOtherGuests` defaults to true: every student would see the e-mail address of all the others.
- Neither core nor auth_loginsteps has a "primary" Google account (D14): `auth_oauth2_linked_login` is a plain list.

The stage in four parts, so that the first does not wait for the test of the others:

| Part | Content | Waits for |
|---|---|---|
| **M10a** | "Who can join" for the room of the activity: guest list and RESTRICTED | nothing to be built; a real account to be trusted |
| **M10b** | teachers as co-hosts (D11) | the test of `spaces.members` on a Calendar room |
| **M10c** | one meeting per group (D12), §3.12.2 | M10a |
| **M10d** | limits per Workspace domain and live streaming (D13) | M10a; research of live streaming |

Design of M10a, as built (version 2026042009). Two rounds of independent readers attacked it before and after the code; what
they found is in the rules below, each with a test:

1. **One choice in "Meeting rules"**: "Who can join without asking", "Do not change" (default) or "Only who takes part in
   this activity". Changed by the organiser or a site administrator (D20), in the activity that has the event of its room.
2. **People first, then the door.** The room is closed only after a read of the event shows the people, and opened before they
   go. On deletion, another room, another organiser and an erasure people go whatever the room does: it may never open. A room
   that has to open and does not is tried once a day, for 180 days when the activity is gone (the other rules of M7 are not:
   a room that goes on recording shuts nobody out).
3. **The choice and what is in force are two things.** The rule is `held`, with the room as it was found and the reason on the
   list, while the activity or course is hidden, there is no student, a restriction is no list of people, the organiser left,
   the event is gone or is of another room, Google refuses the guests, the last class was over a week ago, or the site switch
   is off. It closes again by itself. Only a person's "Do not change" ends it.
4. **The access level uses the engine of M7** (`googlemeet_rules`, rule `access`): recorded before it is sent, read back, undone
   unless a person changed it. A room whose level Google does not tell is not written.
5. **Who is invited** (`meeting_people`): active enrolments with `mod/googlemeet:view`, without suspended, unconfirmed and `nologin`
   accounts and without the organiser, through core's list filter of the activity, its section and, in a subsection, the
   parent. Dates, completion and grades are ignored where every condition must hold. A role, a cohort, another plugin's
   condition or an alternative with a date is no list, and closes nothing.
6. **With which address.** The confirmed Google account linked for the plugin's issuer: the one equal to the Moodle e-mail,
   else the last one, else the Moodle e-mail (D19). The page shows each person the address Google has, and only theirs.
7. **One list per event** (`googlemeet_guestlists`), which outlives the activity until its guests are out: a deleted activity,
   its course or a recycle bin leave nobody behind and lose nobody. The addresses are not stored, only a keyed hash.
8. **Guests of a person stay.** A row of `googlemeet_guests` exists only for an address that was absent from the read before the
   write. Each write is made from a read and sent with its etag; after any ending the event is read again. A refusal means that
   nothing was written, and only a missing answer leaves the row. Whoever is taken out by hand in Google comes back: people
   leave through the course.
9. **Silent and private.** `sendUpdates=none` in every change, those of the schedule included, and `guestsCanSeeOtherGuests` and
   `guestsCanInviteOthers` false in every write of the list (D21). They are never switched back on.
10. **Above the limit** (setting `meetingguestlimit`, 200): staff, then who is in, then the alphabet. An address Google does not
    take leaves out one person, found by halves. A quota is waited for.
11. **When.** Enrolments, roles, groups, visibility, restrictions and accounts mark the lists of a course in one update; a
    scheduled task every five minutes syncs the marked ones, each list once a day and before each class. A cold node and a
    fresh cron need nothing: all the state is in the two tables. Choosing, showing the activity and deleting it sync at once.
12. **Privacy.** Declared, exported and erased here and at Google: the row loses the person and stays until a read shows the
    address gone, and after that so that the person is not invited again.

Left as decided here, to be told apart from the owner's decisions: a person removed by hand in Google comes back (8), the
room opens a week after the last class and the guests stay in that event (3), and turning the site switch off opens every
room and takes the guests out (3).

#### 3.12.2 M10c design: one meeting per group (2026-12-25; D23-D26 accepted by the owner the same day)

D12 says what a group gets: its own Calendar event, room, recordings and attendance. It does not say what a course page shows.
Three models were drawn and attacked by independent readers, against core 5.3 and this code:

| | A. An activity per group | B. One activity, a rooms table | C. One activity, rooms as `googlemeet` rows without a course module |
|---|---|---|---|
| Separation | core's own door, plus one rule | a room on seven tables, 166 places that name the recordings | per row, but 107 places to resolve, plus Moodle's calendar and privacy |
| A forgotten check | a list may show too much; the page stays closed | shows one class to another | mostly finds nothing; an erasure reports success and leaves data |
| Course page | one line per group (a student sees theirs) | one line | one line |
| Course completion | trap: asking everybody for the activity of one group blocks all the others (part 5: one is enough, not two) | one criterion | one criterion |
| Changed lines, tests included | about 8,000 | about 20,000 | about 15,000 |
| D12 complete after | about 4,500 | about 12,000 | all of it |

**Decided: A, in parts, with a single entry for the class as a last and separate part.** That entry answers the two weak points of A
without the cost of C, and it adds to A instead of replacing it:

- It is an ordinary Google Meet activity marked as the entry of a set. It has no room: it sends a student to the activity of their
  group, and shows the teacher the panel of all groups.
- The activities of the groups become "available but not shown on the course page" (core's stealth, `cm_info`), so a student sees one line.
  With `allowstealth` off, or in a course format that refuses it, they stay on the page as in A.
- Its completion is met when the activity of the person's group is, so a course has one criterion for every group. Core's
  progress leaves out what is not on the course page (`get_user_activities_with_completion()`), so nothing is counted twice.
  True when the student looks: core reads the visibility of the viewer, so a teacher or a task that computes the progress of a
  student counts the activities of every group (found in part 5, core's own).

What the code and core impose on every model:

1. **A room is born only in `googlemeet_add_instance()`.** An activity whose creation failed, a duplicate and a group waiting for its teacher
   have no way to get one, and the form refuses to save without a URL. Creating the room later comes first.
2. **A non-editing teacher cannot hold a room.** They lack `syncgoogledrive`, which `creator::problem()` and the sync ask for, and they
   cannot open the activity form, where the meeting rules are. They need a capability and a "Room settings" form of the organiser.
3. **A group restriction does not stop them.** The role holds `moodle/course:ignoreavailabilityrestrictions`, so core lets them into every
   group's activity and `filter_user_list()` puts them on every guest list. The plugin needs a rule of its own.
4. **The report and the attendance list everybody enrolled**, whatever the restriction: the students of the other groups would be absentees.
5. **Names must not mark each other.** "Class - Group 1" is taken for "Class" by the search by name; the set is named "Class · Group 1"
   and every pair is checked with `client::name_marks_activity()`.

The rule of A: `\mod_googlemeet\local\group_fence::allows(int $groupid, \context_module $context, int $userid): bool` (built with
the context of the activity, where `accessallgroups` is asked). Group 0 is open. A group needs
`moodle/site:accessallgroups` or a row in `{groups_members}` (read directly: core's helpers hide some groups), and an active enrolment or
`moodle/course:view`. A missing or unmapped group is closed. `googlemeet_cm_info_dynamic()` calls it, so pages, services, files, the app and the
calendar are held by core; the guest list, the report, the attendance candidates, the reminders, the notices, the alert and the question task call it
themselves, never through `is_user_visible()`, which answers yes when access restrictions are off. `groupid` does not change once
there is a session, recording or attendance row; a restore maps it or closes it.

| Part | Content | Lines |
|---|---|---|
| **1** | Report and attendance follow the restrictions of the activity. Built, see §4 | 500 |
| **2** | Create the room later; an activity can wait for its room; a copy gets its own (D27, D28). Built, see §4 | 1,400 |
| **2b** | A new room for an activity whose organiser left (D29) | 800 |
| **3** | "Room settings" for an organiser who cannot open the activity form (D27). The room of a group: `groupid`, the rule, the capability `mod/googlemeet:holdroom`, the teacher of the group. **D12 is met here**, with activities made one by one. Built, see §4 | 1,900 |
| **4** | "Rooms for groups": one form, a prefilled table of class times, the panel of the set (D30-D32). Built, see §4 | 1,900 |
| **5a** | What misleads: the set and the meeting rules in a restore, closed activities, missing groups, course criteria (D34). Built, see §4 | 600 |
| **5b** | Apply a change to the other groups (D33, D35). Built, see §4 | 1,700 |
| **6** | The single entry of the class | 1,500 |

Parts 1 and 2 serve any of the models. To look at in the browser before part 4: what the course page and the course index show a
non-editing teacher for the activities of the other groups, since core computes that flag before the plugin's callback.

Known and accepted in every model: whoever keeps the Meet link of an old group can knock, or enter a room that is not restricted; a non-editing
teacher with core's question capabilities can preview questions of other groups through core's own page; a room organised by the
editing teacher records by itself only when they or a co-host are in it (M10b).

### 3.13 Attendance pairing screen (owner proposal, 2026-10-21)

Meet reports participants that the matcher cannot tie to a student: another Google account than the
Moodle e-mail, a name without an e-mail, an anonymous or phone participant. Today a teacher can
link one unmatched row to a student per session (`service::link_manually()`; the Google id of a
signed-in participant is remembered so later sessions match it automatically, and a student cannot
be linked twice in one session).

Proposal: a pairing screen per session, two columns: on the left the **absent** students, on the
right the **unmatched** Meet participants (display name, kind signed-in/anonymous/phone, first join,
last leave, minutes). The teacher pairs one with the other; the pairing:

- is stored once: a signed-in participant's Google id is remembered for the activity and maps to
  **one** student only (a second student cannot claim the same id; today nothing checks that
  across sessions), so later sessions pair automatically and nothing is copied to other students;
- for anonymous and phone participants (no stable id) applies to that session only;
- can be undone, which also forgets the remembered id;
- leaves an event in the log (who paired whom).

Stage **M12**; it builds on the existing link action and its tests.

### 3.13.1 Names and e-mails on the pairing screen (owner feedback, 2026-10-22)

The owner asked for the e-mail used in the meeting next to each participant, and noted that the
site shows `alternatename` as the full name (`fullnamedisplay`) while Meet shows another name.

Facts:

- **Meet gives no e-mail.** A participant is `signedinUser {user: "users/{id}", displayName}`,
  `anonymousUser {displayName}` or `phoneUser {displayName}`; the e-mail rule of the matcher exists
  but never fires with the Meet source.
- **Meet's name is the Google account's name** for a signed-in participant (what the person set in
  their Google profile); only someone joining without signing in types a name. Nothing in the Meet
  link, the Calendar event (an attendee's `displayName` is not used by Meet) or the Meet API lets
  Moodle set the name a person shows in the meeting.
- **The matcher's order** (`service::match()`): e-mail (never, see above), the remembered Google
  account of the activity, then the **name**: the Google display name against "first last",
  "last first" and the name as the site displays it (`fullname()`, which follows
  `fullnamedisplay`, so `alternatename` here). A Google name that is the person's legal name while
  the site shows a social name still matches "first last"; one that is neither (a nickname, a
  shortened name, another person's account) does not, and stays unmatched.

Changes:

1. Pairing screen: the absent students' column shows the Moodle e-mail (subject to
   `showuseridentity`, as the report already does); the participants' column shows the kind and,
   once M13 knows the participant's Google account (`sub` recorded by auth_loginsteps), that linked
   account's e-mail and the student it belongs to as a suggestion.
2. Name variants: add `alternatename` alone, `alternatename` + last name, and first + middle + last
   to the candidates' variants (still unique-or-nothing); report on the session view how each
   participant was matched (remembered account, name, by hand) so a wrong name match is visible.
3. M13 makes most of this moot for students who log in with Google: their Meet id is their linked
   account's `sub`, matched exactly.

### 3.14 M11 and M12 implementation spec (2026-10-21; D9 by default)

M8 passed the owner's visual check on staging (2026-10-21). M11 (§3.11) and M12 (§3.13) touch the
same attendance code, so they ship together, version 2026042003. D9 taken by default, to revisit:
staff are the enrolled users holding `mod/googlemeet:viewreports` in the module (teachers,
non-editing teachers, enrolled managers); the staff productivity view is gated by a new capability.

**M11 staff attendance**

1. New capability `mod/googlemeet:viewstaffattendance` (module context, read, `RISK_PERSONAL`,
   archetype manager only) with its lang string; `db/access.php`.
2. Session report (`classes/local/attendance/report.php`, `attendance.php`, its templates): staff
   rows leave the student list and form a "Staff" section above it, organiser first, with role
   name(s) in the course, present/absent, first join, last leave, minutes and minutes late against
   the scheduled start (0 when on time). A viewer without `viewstaffattendance` sees only present
   staff in that section (today's information, now apart); a viewer with it also sees absent staff.
   Students never appear there; staff never appear among absent students (as today).
3. Per-staff summary across the activity's sessions (sessions attended out of held, total minutes,
   average lateness), shown to `viewstaffattendance` holders on the attendance page.
4. Export: the dataformat export gains the staff rows with a role column, absent staff only for
   `viewstaffattendance` holders.
5. Group fences: unchanged rules of `report::is_fenced()` apply to students only; staff rows follow
   the capability, not groups.

**M12 pairing screen**

6. On the session report, for `mod/googlemeet:manageattendance` holders: a "Pair participants"
   view with two columns, absent students (left) and unmatched Meet participants (right: display
   name, kind signed-in/anonymous/phone, first join, last leave, minutes); the teacher selects one
   of each and confirms (POST + sesskey, the existing `link` action and `service::link_manually()`).
7. One identity per student: linking a signed-in participant whose Google id is already tied by a
   manual or e-mail match to another student of this activity is refused with a message naming that
   student (the teacher must undo the other link first). The most recent manual decision for a
   Google id in the activity is the one later fetches follow.
8. Undo ("Unpair") sets the row unlinked and stops later sessions from matching that Google id to
   that student; anonymous and phone participants (no Google id) are paired for that session only.
9. Events `attendance_participant_linked` and `attendance_participant_unlinked` (objectid the
   attendance row, relateduserid the student) on every pair and unpair, with lang strings.
10. Texts in en and pt_br for every new string (section titles, column heads, buttons, refusals,
    capability, events).

Tests: staff split (present staff in the section, absent staff only with the capability, a student
never there); lateness and summary arithmetic; export columns by capability; pairing refused for a
Google id tied to another student, with a control that pairs a free one; undo stops the automatic
match in a later fetch; anonymous pairing does not carry to the next session; events; anti-IDOR on
the link action (an attendance row of another activity). Behat smoke: a teacher pairs an unmatched
participant with an absent student. Mutation-check each guard.

### 3.15 Several Google accounts per user (owner requirement, 2026-10-21)

A Moodle user may have more than one Google account linked to the profile (core
`auth_oauth2_linked_login`, one row per linked account with `issuerid`, `username`, `email`;
`auth_loginsteps` links several Google accounts per person this way). Every place that ties a Google
identity to a Moodle user must consider all of them, not only `user.email`:

- **Attendance matching** (`service::match()`): a Meet participant whose Google account is one of the
  user's linked accounts is that user. Meet returns `users/{id}` for a signed-in participant, not an
  e-mail; the Google account id is the OpenID `sub`. **Checked 2026-10-21 (Moodle 5.2 core, the m502
  and m503 Google issuers): core does not store `sub`.** The Google issuer maps only address, email,
  names, locale, phone and picture, and `\core\oauth2\client::map_userinfo_to_fields()` sets
  `username = email` when nothing maps `username`, so `auth_oauth2_linked_login.username` holds the
  e-mail. Ways to get id-to-id matching: (a) `auth_loginsteps`, which runs the Google login, records
  the `sub` of each linked account (preferred: exact, no extra scope); (b) the Directory/People API
  turns a `users/{id}` into an e-mail, for accounts of the organiser's own Workspace only and with an
  extra admin-consented scope; (c) mapping `sub` to `username` on the issuer is not an option: it
  would change how core matches every existing linked login.
- **Pairing** (§3.13): a participant matched through a linked account needs no pairing; the "one
  identity per student" rule must treat every linked account of a student as theirs (no refusal when
  pairing a student with their own second account).
- **Guest sync** (§3.12): invite every linked Google e-mail of each enrolled user (each counts against
  the guest limit), or only the one the user chose as primary for Meet (decision D14).
- Only linked logins of the issuer the plugin uses (`googlemeet/issuerid`) count; confirmed links
  only (`confirmtoken` empty).

Stage: part of M11/M12 follow-up (**M13**), after the `sub` check.

## 4. Stages

| Stage | Content | Gate |
|---|---|---|
| **M0** probe | `cli/probe_recording_sources.php --cmid=N` (read-only): per session, prints what Calendar `events.get`/`events.instances` attachments, Meet `conferenceRecords`/`recordings`/`transcripts`/`smartNotes` and today's name search each return. The owner runs it on "Bate-papo Moodle" with a real account | answers the three NOT DOCUMENTED rows above; output pasted into this file |
| **M1** trash on the file's state | §3.2 alone, with today's search; tests: a row missing from the search stays, a 404 or trashed file is trashed (mutation-checked) | `mdl phpunit`, phpcs |
| **M2** schema + locator + Meet source | §3.1 source 1, §3.4, §3.6 window settings; transcripts read from the Meet Doc (fixes §1.4) | fakes for the Meet REST calls |
| **M3** Calendar source | §3.1 source 2, new `rest.php` functions `getevent`, `listinstances` | tests per recurrence shape |
| **M4** name search tightened | §3.1 source 3; the `Bate-papo Moodle 2` collision as a test | — |
| **M5** manual linking | §3.3, §3.5, modal (`amd/src`, `mdl grunt`), Behat smoke with the offline issuer | `security-diff-read` skill over the diff (file ids from the client) |
| **M6** texts and help | §5; README "How recordings are found" | lang lockstep |
| **M7** meeting rules | §3.8: probe `spaces.get` on `spaces/{meetingCode}` of a Calendar meeting (read the current config), then the form section, an adhoc task that patches on save and on organiser change, sync-log rows | probe answers which fields a Calendar space accepts |
| **M8** placement and time bar | §3.7: placement on insert, teacher override, the session time bar, extras list | Behat smoke; visual check |
| **M10** entry restricted to the course | §3.12: probe first, then the "Who can join" rule with Calendar guests and/or space members, guest sync on enrolment changes | probe answers which lever works on a Calendar meeting |
| **M11** staff attendance | §3.11: staff section, absent staff, per-staff summary, export, capability | Behat smoke; privacy test |
| **M12** attendance pairing screen | §3.13: two columns, one remembered identity per student, undo, events | Behat smoke; anti-IDOR tests on the link action |
| **M13** several Google accounts per user | §3.15: matching, pairing and guest sync over every linked Google account | needs the Google `sub` of each linked account: option (a) in auth_loginsteps |
| **M11b** decisions of 2026-10-22 on M11/M12 | D9 (staff = viewreports or grade:edit; summary capability to editingteacher), "Move to another student" on the pairing screen, §3.13.1 name variants and e-mail column | PHPUnit + mutation of the new staff rule |
| **M9** UX/UI review | screenshots and notes of every plugin page (teacher, student, admin) saved to `docs/ux-review/` for a later brainstorm; no code | — |

Done: M0 (`72ad7cc`, results `51e3f6b`), M1 (trash on the file's state; mutation-checked: making
the sync trash every row the search missed reddens `test_sync_keeps_row_missing_from_search_while_file_exists`).

M2 (2026-10-21, version 2026042001): §3.9 as specified, with these deviations: the Meet API is read
for sessions that ended in the last 31 days only (`MEET_LOOKBACK`; conference records are kept about
30 days, and a long daily activity would cost about a thousand calls per sync); a pending session
keeps its attempt only until one day after its end (`PENDING_GRACE`); a Meet file Drive is still
processing also marks its session pending; a Drive id already stored by another activity is
skipped, as the name search does; `recordingsources_desc` leaves the Calendar sentence for M3; an
extra `sessionwindow_invalid` string; the relink notice reads `meetscope_relink_notice` when
attendance is off. Mutation-checked (7 gates, pgsql and MariaDB): one session's recording never
closes another, pending stays open, the grace ends it, a recording outside every window is not a
candidate, a trashed or foreign Meet file is dropped, a manual row is never rewritten.

M11b (2026-12-23, version 2026042006): D9, "Move to another student" and §3.13.1 items 1 and 2. Choices
beyond the text:

- The pairing screen lists every matched participant, not only the pairs made by hand: the wrong match a
  move corrects is one made by the name. It opens with everybody matched too, and lists the staff matched.
- A move or an undo posts the student the page showed and is refused when that is no longer the one
  stored. A move logs both events. A participant without a Google account who is moved is left unmatched in later sessions,
  as "not this student" already did: the name fits the first student and is not a proof for the second.
- An account tied by a manual link of another session is still refused (§3.14 item 7), now naming that
  session, where the same screen moves it.
- People write the middle and the alternate name in their own profile, so neither takes a name that fits
  somebody's own "first last" ("Ana Ruiz" stays Ana Ruiz Pérez's, "João Pedro" could be any João Pedro).
  The alternate name alone needs two words.
- The linked Google e-mail in the participants' column waits for M13.
- "Staff" by `moodle/grade:edit` holds for the attendance only: the viewing report still leaves out the
  holders of `mod/googlemeet:viewreports` alone.
- `moodle/grade:edit` is a write capability, which core takes from everybody in a frozen context: there a
  role that only grades is listed among the students.
- Names are compared without acute accents, cedilla and dieresis, but ã, õ, â, ê and ô still count: "João"
  does not match "Joao". Folding them also changes the hash an erased participant leaves
  (`privacy::erased_id()`), so it needs a step of its own.

M5 (2026-12-24, version 2026042007): §3.3 and §3.5, D3 as recommended (organiser only). Choices beyond the text:

- One field takes a name or a pasted link, instead of a search box and a second field; the list is one of
  radio buttons, and the dialogue stays open after a link, for the next class. The page is loaded again when it closes.
- Any `video/*` file can be linked, not only MP4: the player is Drive's own preview.
- The organiser stands for a file they chose (`recording_locator::vouches()`): its transcript and notes are
  looked for and it is shared, whatever its name. As that name can be anything ("class.mp4"), a caption file
  is taken only when it is named exactly like the video, and notes are searched by name only when the video's
  still has the date Meet writes in it. Undoing the link takes that word back for the sharing too.
- A copy or a restore never says that the organiser linked a file, or a backup could name any file of theirs.
- Refused in a "Log in as" session: the list shows the private videos of a person. The sync has no such check
  (it shows nothing of the Drive).
- "Unlink" deletes for good, as from the trash, so the sync of that activity does not import the file again;
  another activity of the course may, unlike with a recording deleted for good (which stays deleted for all of them
  when it was linked and unlinked afterwards). Linking it again reuses the row.
- A video saved more than two days away from its session is dated by the session, or an old class uploaded now
  would be the newest of the list.
- An erasure now marks the recordings deleted for good too, and the mark is kept by a deletion and a copy, and
  taken by any new row of the same file, restored ones included: before M5 nothing could bring such a file
  back. It lasts while the site has a row of the file (deleting the activity takes it away), and an erasure does
  not reach the rows other activities already had.
- Not done: moving a recording the sync already stored to another session (the dialogue says that it is already
  in the activity); a list of the past sessions without a recording on the page (the dialogue marks them); a limit of
  searches per person (each uses the organiser's own Google quota).

M10c part 1 (2026-12-25, version 2026042010): the report and the attendance follow the restrictions of the activity
(§3.12.2). `access_list` holds the rule the guest list already had, in two answers: `certain()`, none when Moodle's lists do
not say, for closing a room; `narrow()`, as well as they say, for showing who takes part. Choices beyond the text:

- Only the absent are fewer. Whoever came is present, matching by name still looks at the whole course (a namesake in
  another group must stay a doubt), and the pairing view offers the students of the other groups under a heading of their own.
- Staff kept out are not absent either; the staff summary lists them only for what they attended.
- The viewing report drops who lost access, as core's assignment does with its participants: what they watched stays
  stored. The counts beside each recording still count everybody who opened it, for a teacher not fenced to groups.
- A restriction to a group whose members the viewer may not see is not applied, so nobody is taken for kept out. One to a
  grouping, or to "any group", is applied as core applies it, whatever the visibility of its groups.

M10c part 2 (2026-12-25, version 2026042011): the room of an activity can be created later (`room_creation`). Choices beyond the text:

- One function makes every event, the add form's included. From the activity page the event id is the same at every try of the
  same person, on the same site, so a retry reads the event of a lost answer instead of making another; an event Google makes
  no room for is deleted, and the next id is used, a new one after three. Nothing about an attempt is stored. The add form
  has no activity id yet: a lost answer there, with a deletion that does not get through either, leaves an event behind.
- Who creates it: `syncgoogledrive`, an active place in the course, and the existing rule of who may change the room (the
  organiser, a site administrator, anybody while there is no organiser). Leaving the room of a source also takes
  `manageactivities`. Not in a "Log in as" session. Only while a class is still to come.
- A new organiser empties the recording filter: who wrote it is not known, and the notice says so before. The classes already over are closed for auto-sync and
  attendance, except in a copy, whose last class may have been recorded in the old room.
- A form saved with the room, organiser and filter it was opened with changes none of them (`creator::unchanged()`), and what
  the organiser alone decides is asked again under the lock of the save: the room may have been created after the form was
  opened. An editor can still name themselves organiser in the form, as before.
- A copy without an organiser comes with auto-sync off. Creating its room does not switch it on, because nobody can tell that from a
  choice of the teacher: the message about the new room says that it is off, and where to change it.
- A shared room is said to be shared, not copied, in a blue notice: two activities may meet in one room on purpose.
- The session of the person stays open while Google answers, so that a login Google refuses can be forgotten in it.
- `organisersince` is written where the account changes (creation, form) and travels in a copy. Recordings older than it are no
  longer trashed on a 404, at the price that one really deleted in the other Drive stays listed.
- **To try with a real account before trusting it**: a second insert with the same id (409), a series whose first class is past, and a
  room Google answers as pending.

M10c part 3 (2026-12-25, version 2026042012): the activity of one group (`group_fence`, `group_choice`, `room_settings`). Eight
readers attacked the draft before any code; what they changed:

- Two questions, never one. `group_fence::allows()` says who may enter, whoever sees all groups included. `only_members()` says who takes
  part: the group and the organiser. With one question every editing teacher would be absent from the classes of every group.
- In `googlemeet_cm_info_dynamic()` the restriction is set before the visibility: core's `set_available()` computes the access again
  and gives it back to the roles that ignore restrictions, the very ones to keep out.
- Matching a participant to a person is not narrowed by the group: a visitor is still known. Only absences are.
- The sync asked for `editrecording` besides `syncgoogledrive` in four places. `creator::may_sync()` and
  `sync_manager::can_request()` are the only answers now; hiding, deleting and linking by hand keep their capabilities.
- What freezes the group: a recording row (trash and purged ones too), an attendance row (erased ones too), or a class that began while the
  activity had a room of its own. Read again under the lock of the save.
- The organiser must be able to organise the new group: else the meeting would stay with somebody shut out, and the teacher of
  the new group could not create another.
- A room never serves activities for different people. A copy given another group, and a group restored where the original has
  the room, start without room, organiser and filter. A copy that came with recordings keeps its group.
- With the group gone the organiser left with it, which by the rules of M10a would open the room: here it stays closed, and only
  the guests go out.
- Names (planned for part 4) could not wait: "Class" took the file of "Class - Group 1", which shows a recording of a group to
  the whole course. The longest name of the activities of one organiser wins, and a tie is nobody's.
- A restore uses the same group id only on the same site, and closes the activity when it cannot tell the group.

The written code was read by four more, whose ten findings are fixed with a test each, and looked at in the browser, which found
one that nobody had read: core's page for a refusal (`/cms/<id>/restricted`) shows the description from the database. A hook
puts there why the person does not enter.

Left as it is: a teacher of another group reads the name on the course page (core decides that before the plugin is asked);
core's course reports; an editing teacher without `accessallgroups` deleting or copying from the course page; the organiser linking by
hand a video of another group, which is their own act on their own file.

M10c part 4 (2026-12-25, version 2026042013): the activities of all the groups (`group_set`, `group_activities`, `group_panel`).
Three designs were compared: a page of the set with a table (chosen), the table inside the activity form (a failure while saving
would lose everything that was typed, and a new group in week 5 would need another page), and a course page with a form of its own
(every setting again, and hard to find). Choices beyond the text of §3.12.2:

- The set is a random key in a column, read together with the course. No table: a set has nothing of its own to store.
- The new activities go through `add_moduleinfo()` from an allow-list, never `duplicate_module()` nor a copy of the record, which bring
  recordings, organiser and event. A test reads the columns of the table: a new one that is in no list fails.
- One transaction per activity under one lock per course. What was added stays when a later one fails, and a second send adds only
  what is missing: a double click makes nothing twice.
- Only equal names are refused: since part 3 a file goes to the longest name, so "Morning" and "Morning (A)" can stand side by side.
- The suggested first date is the next class of the first activity's own series, which keeps an every-other-week rhythm and jumps
  the holidays.
- Forty groups with 61 classes each took 2.5 seconds on the development machine, so there is no limit per send.
- Whoever sees all groups but may not know who is in a hidden one reads "A group you cannot see".
- What the review of the code changed: a restriction to "the previous activity" is given to the new activities with that activity
  named, or each group would wait for the activity of the one before it, and what waits for the first activity in that way is
  named on the page before anything is added; the choice of AI actions is copied as it is stored,
  for core reads a form that says nothing as all of them off; a restriction of a type the site has switched off is refused
  before anything is typed, since leaving it out would let more people in; rules the site does not offer are not copied, or
  they would start one day in a room whose organiser was never told; and the fields of a group are hidden by the style sheet
  until it is ticked, because core's "select all" does not tell `hideIf()`.
- Found on the way: the error of a series longer than a year was attached to an element inside a group, where nobody saw it.

Not done, on purpose: a task for many rooms, rooms by service, other class hours twice for one group in the table, and
applying a change to the other groups (part 5).

M10c part 5 (design of 2026-12-26). Three designs were attacked by two readers: a page that compares the activities kind by kind, the
moment of the change (what was just saved is offered to the others), and the smallest set of named changes, which was chosen. A
difference between two activities may be a colleague's choice, and nothing stored says what they had in common: so one change is
given at a time, to groups that are ticked, after showing what happens in each. Applied (D33): exclusion periods (also taken
out), cancelled classes, "Repeat until", description, files, reminders, the lists of the page and the search for recordings. Never:
name, group, times, room, organiser, meeting rules, attendance, completion, restrictions. Core does show/hide, move, delete and
the completion rules in bulk.

M10c part 5a (2026-12-26, version 2026042014): `group_criteria`, `group_set::restored_key()`, the panel. Choices beyond the text:

- One activity of a group is enough to block the course: core folds every criterion, also of an activity the person cannot enter. The
  test runs thirteen combinations of conditions through core and compares who completes with what the warning says.
- "ANY selected activities" is advised only when nothing but one activity per group is selected: beside a quiz, finishing the quiz
  would be enough. With "any", a group whose activity is not selected is the one named, which is what happens when a group is added
  in week 5. People in no group are not named: the panel is about groups. An activity whose group is gone stops everybody, and has its
  own sentence.
- A set is told by a new key at each restore (hash of the old one and the id of the restore), except back from the recycle bin. A copy
  of one activity alone has none, nor have the copies of a section, which core makes one by one.
- Meeting rules wait only where the restore takes the room away. A copy that keeps the address of the room still has none.
- The number of groups without an activity is for who may add them, and only in a set of two or more.

M10c part 5b (2026-12-26, version 2026042015): `group_changes`, `activity_state`, `output\group_change`, `groups_change.php`. Choices
beyond the text:

- The first step is a list of links and lists only what at least one other activity would get, so it is short when little differs.
- Everything is told by what it is (days, file name), never by the id of a row, which a save of the form writes anew. A period is the
  same when its days are: the name is optional.
- What was shown travels with each tick as a hash of the change and of all that decides it in the other activity (its times,
  periods, cancelled classes, description, files and settings). Under the lock of its schedule everything is read again:
  "nothing to change" is asked before the hash, so sending twice is harmless, and any other hash changes nothing and says so.
- `schedule::rewrite()` writes the classes that were shown to enter and to leave, and does not make the series again as a save of the form
  does: after a course reset the classes of a series may stand on other weekdays than its settings, and cancelling one would have
  moved them all. Nothing enters what is past. Description, files and settings never pass through it.
- One activity that fails does not stop the others, unlike in part 4: they do not depend on each other.
- Part 4 chose the settings a new activity takes; a test asks that each of them is given here or is in `NOT_GIVEN`.

Not done, on purpose: undoing (the same page takes out a period or a file), a message after each save of the form, restrictions,
completion and visibility (core has them in bulk, but for restrictions), and a settings form somebody left open, which writes back
what it was opened with, as between two editors today.

M8 (2026-10-21, version 2026042002): §3.10 as specified. Choices beyond the spec: moving a
recording to the extras also hides it from students; asking for the placement a recording already
has keeps its visibility (security read F1); a placement recomputed by the sync keeps the row's
visibility; the guest check runs before `require_capability`. Not done: the mobile app and the
practice list do not split extras from class recordings (security read F2, consistency only: hidden
extras never reach students). Mutation-checked (7 gates, pgsql and MariaDB): manual placement kept,
extra inserted hidden, web service scoped to the activity, guest refused, same placement keeps
visibility, short and out-of-schedule recordings are extras.

M11 + M12 (2026-10-21, version 2026042003): §3.14 as specified, plus: remembered Google accounts
are per activity (they were read course-wide); the refusal names the tied student only inside the
teacher's group fence (security read finding 1); the one-identity rule follows the matcher's
latest decision and frees an account whose student left (finding 2). Mutation-checked (8 gates,
pgsql and MariaDB): remembered per activity, latest decision wins, one identity per student,
refusal respects the fence, a student who left frees the account, absent staff and the summary
need the capability, staff out of the student list. Open: the link success message still promises
automatic matching for anonymous and phone participants; an e-mail match is re-stamped at every
fetch (no effect while Meet returns no e-mail).

M4 (2026-10-21, no version change): the starts-with check is gone; the activity name must stand
whole in the file name (`client::name_marks_activity()`: not inside a word, then "(", "-", the
extension or the end), so "Bate-papo Moodle" no longer takes "Bate-papo Moodle 2 - ...". The
folder clause and the createdTime session window were already in place since M2.
Mutation-checked with M9's date fix (3 gates, pgsql and MariaDB).

Every stage: version bump `20260420XX` + `CHANGELOG.md`; release `v5.2-r2` after M6. Full
pipeline once per pull request (fleet rule 4).

## 5. Texts (en / pt_br)

Keys are new unless marked (changed). Both files stay alphabetically sorted.

| Key | en | pt_br |
|---|---|---|
| `autosynchours_help` (changed) | Hours to wait after a scheduled session ends before automatically looking for its recording. Set to 0 to disable auto-sync (teachers can still sync manually). If the recording is not ready yet, the sync retries as set site-wide in "Max sync attempts" and "Retry interval". | Horas a aguardar após o término de uma sessão programada antes de procurar automaticamente a gravação dela. Use 0 para desativar a sincronização automática (o professor ainda pode sincronizar manualmente). Se a gravação ainda não estiver pronta, a sincronização tenta de novo conforme "Máximo de tentativas de sincronização" e "Intervalo entre novas tentativas", definidos para o site. |
| `event_recording_linked` | Recording linked | Gravação vinculada |
| `event_recording_unlinked` | Recording unlinked | Gravação desvinculada |
| `linkrecording` | Link a recording from Drive | Vincular gravação do Drive |
| `linkrecording_alreadylinked` | This video is already linked to this activity. | Este vídeo já está vinculado a esta atividade. |
| `linkrecording_done` | Recording linked to the session of {$a}. | Gravação vinculada à sessão de {$a}. |
| `linkrecording_help` | Use this when the automatic sync did not find a recording, for example because it started before the scheduled time or was renamed. Only videos in the organiser's Google Drive can be linked; the file stays in Drive and is played from there. | Use quando a sincronização automática não encontrar a gravação, por exemplo porque ela começou antes do horário agendado ou foi renomeada. Só é possível vincular vídeos do Google Drive do organizador; o arquivo continua no Drive e é reproduzido de lá. |
| `linkrecording_none` | No videos found in your Google Drive for this period. | Nenhum vídeo encontrado no seu Google Drive neste período. |
| `linkrecording_notowner` | This file does not belong to the organiser's Google account ({$a}). | Este arquivo não pertence à conta Google do organizador ({$a}). |
| `linkrecording_notvideo` | The selected file is not a video, or Google Drive has not finished processing it. | O arquivo selecionado não é um vídeo, ou o Google Drive ainda não terminou de processá-lo. |
| `linkrecording_search` | Search your Google Drive | Pesquisar no seu Google Drive |
| `linkrecording_session` | Session | Sessão |
| `linkrecording_url` | Or paste the Google Drive link of the video | Ou cole o link do vídeo no Google Drive |
| `recordingsource` | Found through | Encontrada por |
| `recordingsource_calendar` | Google Calendar event | Evento do Google Agenda |
| `recordingsource_drivesearch` | Drive search by name | Busca no Drive pelo nome |
| `recordingsource_manual` | Linked manually | Vinculada manualmente |
| `recordingsource_meetapi` | Google Meet meeting record | Registro da reunião no Google Meet |
| `recordingsources` | Where to look for recordings | Onde procurar as gravações |
| `recordingsources_desc` | Sources the sync uses, in this order. The Google Meet meeting record is the most reliable and finds recordings made outside the scheduled time, but needs the Meet read-only permission (teachers are asked to link their Google account again). The Calendar event only holds recordings started at the scheduled time. The search by name depends on file names Google may change. | Fontes usadas pela sincronização, nesta ordem. O registro da reunião no Google Meet é a mais confiável e encontra gravações feitas fora do horário agendado, mas exige a permissão de leitura do Meet (os professores precisarão vincular a conta Google de novo). O evento do Google Agenda só contém gravações iniciadas no horário agendado. A busca pelo nome depende de nomes de arquivo que o Google pode mudar. |
| `sessionnorecording` | No recording found for this session | Nenhuma gravação encontrada para esta sessão |
| `sessionwindowafter` | Session window: minutes after the end | Janela da sessão: minutos após o término |
| `sessionwindowafter_desc` | A Google Meet meeting that ends up to this many minutes after a scheduled session still belongs to it. | Uma reunião do Google Meet que termine até esta quantidade de minutos depois de uma sessão programada ainda pertence a ela. |
| `sessionwindowbefore` | Session window: minutes before the start | Janela da sessão: minutos antes do início |
| `sessionwindowbefore_desc` | A Google Meet meeting that starts up to this many minutes before a scheduled session belongs to it, so a recording started early is found. | Uma reunião do Google Meet que comece até esta quantidade de minutos antes de uma sessão programada pertence a ela, para que uma gravação iniciada mais cedo seja encontrada. |
| `sync_info` (changed) | Wait at least 10 minutes after the meeting for Google to save the recording in the organiser's Google Drive (folder "Google Meet"). The sync looks for it in the Google Meet meeting record, in the Google Calendar event and, last, by file name; if none finds it, use "Link a recording from Drive". A recording removed from Drive is moved to the activity trash at the next sync. To record, neither your Drive nor your organisation's may be full. More in the Google Meet Help Center: https://support.google.com/meet/answer/9308681 | Aguarde ao menos 10 minutos após a reunião para que o Google salve a gravação no Google Drive do organizador (pasta "Google Meet"). A sincronização a procura no registro da reunião do Google Meet, no evento do Google Agenda e, por último, pelo nome do arquivo; se nenhuma a encontrar, use "Vincular gravação do Drive". Uma gravação removida do Drive vai para a lixeira da atividade na próxima sincronização. Para gravar, nem o seu Drive nem o da sua organização podem estar cheios. Mais na Central de Ajuda do Google Meet: https://support.google.com/meet/answer/9308681 |
| `sync_meetscope_missing` | Recordings are looked up only in the Calendar event and by file name, so a recording started before the scheduled time may be missed. Link your Google account again to grant Google Meet access. | As gravações são procuradas só no evento do Google Agenda e pelo nome do arquivo, então uma gravação iniciada antes do horário agendado pode não ser encontrada. Vincule sua conta Google de novo para conceder o acesso ao Google Meet. |
| `unlinkrecording` | Unlink recording | Desvincular gravação |
| `unlinkrecording_confirm` | Unlink "{$a}" from this activity? The file stays in Google Drive. | Desvincular "{$a}" desta atividade? O arquivo continua no Google Drive. |

Texts for §3.7 and §3.8:

| Key | en | pt_br |
|---|---|---|
| `meetingrules` | Meeting rules | Regras da reunião |
| `meetingrules_help` | Applied to the Google Meet room of this activity by the organiser's Google account. "Automatically" starts when the organiser, a host or a co-host joins, not when any participant joins. Some rules need a Google Workspace edition or a Gemini licence; a rule Google refuses is reported on the sync status page. | Aplicadas à sala do Google Meet desta atividade pela conta Google do organizador. "Automaticamente" começa quando o organizador, um anfitrião ou um coanfitrião entra, não quando qualquer participante entra. Algumas regras exigem uma edição do Google Workspace ou uma licença do Gemini; uma regra recusada pelo Google aparece na página de status da sincronização. |
| `meetingrule_autorecording` | Record automatically | Gravar automaticamente |
| `meetingrule_autotranscription` | Transcribe automatically | Transcrever automaticamente |
| `meetingrule_autosmartnotes` | Take notes with Gemini automatically | Fazer anotações com o Gemini automaticamente |
| `meetingrule_access` | Who can join without asking | Quem pode entrar sem pedir |
| `meetingrule_access_default` | Organisation default | Padrão da organização |
| `meetingrule_access_open` | Anyone with the link | Qualquer pessoa com o link |
| `meetingrule_access_trusted` | People in the organisation and invited guests | Pessoas da organização e convidados |
| `meetingrule_access_restricted` | Only invited people | Somente pessoas convidadas |
| `meetingrule_default` | Organisation default | Padrão da organização |
| `meetingrule_on` | On | Ligado |
| `meetingrule_off` | Off | Desligado |
| `recordedspan` | Recorded {$a->start}–{$a->end} ({$a->duration}) | Gravado das {$a->start} às {$a->end} ({$a->duration}) |
| `recordingextras` | Other videos of this meeting | Outros vídeos desta reunião |
| `recordingextras_help` | Recordings made outside the scheduled time or shorter than {$a} minutes. They are hidden from students until you show them. | Gravações feitas fora do horário agendado ou com menos de {$a} minutos. Ficam ocultas para os alunos até você exibi-las. |
| `recordingmakemain` | Show as a class recording | Exibir como gravação da aula |
| `recordingmakeextra` | Move to other videos | Mover para outros vídeos |
| `recordingrunspastend` | Recording continued {$a} min after the scheduled end | A gravação continuou {$a} min após o fim agendado |
| `sessionwindow_toolong` | The session window cannot exceed 24 hours, the longest Google Meet meeting. | A janela da sessão não pode passar de 24 horas, a duração máxima de uma reunião do Google Meet. |

`sync_info` today points at a `notifications.google.com` tracking URL while showing
`support.google.com/meet/answer/9308681` as its text; the rewrite links the real Help Center page
(the final markup keeps the existing `<p>`/`<a>` structure).

## 6. Owner decisions

- **D1 Meet scope.** Request `meetings.space.readonly` whenever the Meet source is on (Sensitive:
  the site's OAuth app must be verified by Google, and every teacher relinks once), or keep it tied
  to attendance and live with Calendar + name search for sites without it. Recommendation: request
  it; it is the only documented source for early recordings and for transcripts and notes by id.
- **D2 Name search.** Keep it as the last fallback (default on) or off by default. Recommendation:
  on for v5.2-r2, off once M0 and a few weeks of `source` counts show the other two cover it.
- **D3 Who may link manually.** Organiser only (same rule as the sync today) or any teacher with
  `syncgoogledrive` linking a video their own Google account owns. Recommendation: organiser only;
  a video in someone else's Drive breaks when that person leaves.
- **D4 Window defaults.** 60 minutes before, 180 after, site-wide, with a per-activity override
  (owner requirement §3.7), capped at 24 h in total.
- **D5 Calendar Docs without the Meet API.** M0 showed localised titles ("Anotações do Gemini") and
  the transcript inside the notes Doc. Recommendation: kind from the Meet API when it answers,
  otherwise from the MIME type only (Google Doc = notes with transcript); never from the title.
- **D6 Extras for students.** Hidden from students until a teacher shows them (recommended: a
  wrong-link or camera-left-on recording should never reach students unreviewed), or visible in
  the collapsed list.
- **D7 Meeting rules defaults.** Which rules a new activity starts with (recommendation: all
  "organisation default", i.e. no patch, until the teacher picks one), and whether the site can
  lock some of them.
- **D15 (was D7) Where an activity starts. DECIDED 2026-12-24.** All three rules "Do not change"; no site lock in the first version.
- **D16 Site switch of the meeting rules. DECIDED 2026-12-24.** Off by default: turning it on asks the organisers who use a rule to link their
  Google account again.
- **D17 Access. DECIDED 2026-12-24.** "Who can join without asking" leaves M7 and is built in M10 with the guest list.
- **D18 Who changes the rules. DECIDED 2026-12-24.** The organiser or a site administrator only; other teachers see them read-only.
- **D8 Short-recording threshold.** `extraminutes` = 2 by default; the owner's real recordings of
  2026-10-21/22 will show whether 2 is right.
### Decisions of M10 (2026-12-24, §3.12.1; all four accepted by the owner)

- **D19 A student without a linked Google account.** Invite the Moodle e-mail, which works when it is a Google account and does
  no harm when it is not (they knock, as today), or leave them out until they link one. DECIDED: invite it.
- **D20 Who decides, and the site switch.** The organiser or a site administrator, as in D18, and a switch `meetingaccess` of its
  own, off by default, because turning it on sends students' addresses to Google. DECIDED.
- **D21 Guests do not see each other.** The list is hidden from guests and they cannot invite others. The organiser sees it.
  DECIDED.
- **D22 Order of the parts.** M10a first, then M10b (co-hosts) with the answer of the test, M10c (groups), M10d (limits and live
  streaming). DECIDED.

### Decisions of M10c (2026-12-25, §3.12.2; all four accepted by the owner)

- **D23 What the course shows.** An activity per group, in parts, with a single entry for the class as the last part (A), or one activity
  whose rooms are rows of their own (C). DECIDED: A.
- **D24 The group's non-editing teacher.** A new capability, on by default, to create the room of their own group, sync it and set its meeting
  rules. Not to hide or delete recordings nor to correct attendance. DECIDED.
- **D25 Teachers of other groups.** Shut out of the rooms, recordings and attendance of a group that is not theirs, although core would let them
  in. Whoever holds `accessallgroups` sees everything. DECIDED.
- **D26 Editing teachers as guests.** Only the group and its teachers are invited; a choice, off by default, invites the editing
  teachers too. DECIDED.

- **D27 Room settings.** The screen for the meeting rules outside the activity form goes to part 3, with the first organiser who
  cannot open that form. DECIDED.
- **D28 Trying again.** A click, not a background task: the person is on the page. Part 4 may add a task for many rooms at once. DECIDED.
- **D30 Who creates the rooms of the groups (part 4).** Nobody when the activities are added: the teacher of each group in the
  activity, or the person who coordinates, one click per group. A task that makes many rooms with one click is looked at again
  after somebody used the page with many groups. DECIDED.
- **D31 Meeting rules of the first activity (part 4).** Copied, waiting for the room, and shown to whoever creates it. DECIDED.
- **D32 Where the table may start (part 4).** From any activity, one for everybody included, with a notice that it stays open to
  everybody. DECIDED.
- **D33 Which changes are applied to the other groups (part 5).** What changes during a term, and also the reminders, the lists of the
  page and the search for recordings, each shown only when it differs. DECIDED.
- **D34 Meeting rules in a copy of the course (part 5).** Those of an activity that loses its room wait for the new one, and are shown to
  whoever creates it, as in D31. DECIDED: until then they were lost.
- **D35 Two deliveries (part 5).** First what misleads today, then the page that applies a change. DECIDED.
- **D29 An organiser who left.** Replacing their room touches rules, guests and attendance at once, and is a part of its own (2b). DECIDED.

### Owner decisions of 2026-10-22 (D9-D14)

- **D9 Staff in attendance — DECIDED.** Staff = enrolled holders of `mod/googlemeet:viewreports`
  **or** of core's grading capability `moodle/grade:edit` (the module defines no grading capability
  of its own), so a "moderator" role without report access counts.
  The productivity summary gets its own capability, default **editing teacher and above** (the M11
  `viewstaffattendance` archetypes move from manager-only to editingteacher + manager).
- **D10 Entry restriction — DECIDED.** A per-activity setting "Who can join", default **no
  restriction**. With restriction on, the guest list is the users who can reach the activity, each
  counted **once** (a user with several enrolments is one guest; only active enrolments count:
  `get_enrolled_users(..., onlyactive = true)` returns distinct users, and a test pins it).
  - Students the plugin cannot tie to a Google account (no Google linked login for the issuer) see
    a short, gentle notice under the join button: their e-mail does not look like a Google
    account; to have attendance recorded automatically, join with the Google account they linked
    (with a link to link one). The notice is a hint, never a block.
  - Homonyms: a name match can be wrong, so the pairing screen gains **"Move to another student"**
    (unpair from one, pair with the next in one step) besides Unpair.
  - **Above the guest limit**: the activity form warns, suggests splitting into groups, and if the
    teacher keeps it, says the rule: co-hosts first, then students in alphabetical order up to the
    limit, "N students are left out", naming the count.
  - Future brainstorm (not a stage yet): combine this attendance with `mod_attendance` (sync or
    link the two records for the same session).
- **D11 Teachers as co-hosts — DECIDED.** The teachers of the same group are added as co-hosts
  (space members, role COHOST). Google's co-host limit to be measured in M10 (Meet help speaks of
  up to 25 co-hosts; not verified on an API page).
- **D12 Separate groups — DECIDED.** One meeting per group (own Calendar event, room, recordings,
  attendance). The room of a group is created either by that group's teacher with their own Google
  account, or by the editing teacher who then adds the group's teacher as co-host: both supported.
- **D13 Limits and live streaming — DECIDED.** The admin sets the limits **per Google Workspace
  domain** (one site can serve several institutions, each with its own Workspace, all using the
  same OAuth app): a table of domain → participant limit, guest limit, live streaming available.
  The domain is known once the room exists (the organiser's account), so the checks run after room
  creation; an unknown domain uses a site default. Live streaming appears as an activity option
  only when the limit is reached, with the warning; the teacher decides whether to turn it on.
  To verify in M10: whether the OAuth app (Google Cloud, "External" user type) is usable by other
  Workspace organisations, which admins must allow it, and what verification Google requires for
  the sensitive Meet scopes.
- **D14 Linked accounts as guests — DECIDED.** Only the **primary** account is invited. Under the
  join button the activity shows which account that is ("You will join as name@example.com").
