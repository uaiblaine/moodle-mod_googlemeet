# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## Unreleased

### Security

- The name of a recording could add attributes, a script included, to its "Actions" button in the list.
- What a person put in the trash or deleted stays out of copies, restores and the other activities of the
  course, and a copy no longer vouches for a name the organiser never saved.
- Transcripts and notes erased by a data request stay erased in every sync, in the AI analysis, in copies, in
  a recording deleted for good whose file comes back, and in any other activity the file enters.
- Teachers who cannot open a hidden recording can no longer read, change or publish its questions.
- Only the organiser or a site administrator changes the recording filter and the room URL, which decide
  what is looked for in the organiser's Google Drive. A file found only through a name somebody else gave the
  activity enters hidden and is not shared.
- A recording is shared "anyone with the link" only while students can see it, and the plugin takes back
  the sharing it gave. Files shared before this version stay shared, and turning the setting off revokes nothing.
- Every sync checks that the linked Google account is the organiser's, before anything is searched or shared.
- The address of a recording and of the room are printed only as Google Drive and Google Meet
  addresses, in the player, the links, the app and the calendar exports; a restore cleans them.
- Gemini notes reach students only after a teacher releases them, when AI content is reviewed first
  (`requireaireview`, now for both). Notes already stored start as not released. The transcript part
  is cut whatever the language of the document, and a document is no longer taken by a loose name.
- The HTML and PDF downloads of the attendance and of the viewing report escape names and headings.
- Requests to Gemini, the Drive download and the subtitles verify the server's certificate and have time
  and size limits. A server behind an inspecting proxy needs its authority in the trust store.
- The transcript and an unreviewed summary are no longer returned to a role that may only generate them.
- New-recording notices skip people who cannot open the course, and question statistics follow the
  separate groups of the course.

### Added

- "Participation", one page in place of "Viewing report" and of the list of sessions of "Attendance". It says of each student how
  many classes they followed, live or by the recording, and who is falling behind; shows a map of students by classes, one student
  class by class, the classes with what is left to resolve, the practice questions most got wrong and the staff. Its tables are
  filtered, searched and sorted on the server, have columns to choose (kept in the new user preference
  `mod_googlemeet_participation_columns`), show 30 rows at a time and download what they show. The e-mail is a column to choose, and
  no longer always there. The old addresses lead to the new page.
- Each download of the participation is in the log: new event "Participation downloaded".
- A person whose Google account is not the one of their Moodle e-mail connects it, once, and the attendance recognises them by its id
  in every activity. The link is under the join button and in the profile; the page `accounts.php` shows each account, how it was learnt,
  and removes it. Logging in to Moodle with Google teaches the account as well, unless `auth_loginsteps` keeps that record. An
  account two people claim identifies neither, and whoever may edit accounts can remove one. A new account finds its person in the
  classes already read where nobody was recognised, without asking Google again. New table `googlemeet_account`, events for an
  account connected, removed and refused, a notification to whoever has an account connected, and ad hoc task "Look for a person in the classes already read".
- The attendance keeps each time a person entered and left a class, and whether they ran it when it was read, for the rule of
  minimum time that comes next. No page shows them yet. They are deleted after `attendancepassdays` days (180 by default, 0 = always
  kept) by the new task "Delete old entries and exits from the attendance". The classes of the last 28 days are read once more after
  the upgrade to have them; nothing else of those classes changes. New columns `googlemeet_attendance.spans` and `isstaff`.
- The attendance of a session and its download show when each person clicked to join in Moodle, from the site's log. The
  column is there when somebody listed clicked. A click is not attendance.
- The attendance tells people by their Google account, whatever name and e-mail they have in Moodle: the organiser always, enrolled
  or not, and whoever signed in or linked that account with `auth_loginsteps`, where it is installed, with each of their
  accounts. The page says how each person was told. A teacher's decision about an account still wins, and the account of
  somebody who is not in the class no longer gives the presence to a namesake.
- An activity can be for one group of the course ("Who this activity is for"), stage M10c. Only its members and
  whoever sees all groups enter: the page, the room, the recordings, the report, the attendance, the notices, the app and
  the services are closed to everybody else, the teachers of the other groups included, whom an access restriction does not
  stop. Two activities for different people never share a room, and a file found by its name goes to the activity with the
  longest name in it. New columns `googlemeet.groupid` and `googlemeet.guestallgroups`.
- A non-editing teacher holds the room of their own group: they create it with their Google account, sync its recordings and
  set its meeting rules on the new page "Room settings". New capability `mod/googlemeet:holdroom`, on for teachers.
- The organiser chooses whether the teachers who see all groups are invited to the meeting of a group.
- Activities for all the groups of a course, made from the one of the first group: the page "Groups" of an activity shows
  each group's next class, room and last recording side by side, and adds the activities that are missing with a table of names
  and class times. They start without a room, which the teacher of the group or the person who coordinates creates with one
  click; the meeting rules of the first activity wait for it. New column `googlemeet.groupset`.
- A change of one activity applied to the activities of other groups ("Apply a change to the other groups", on the page "Groups"): one
  exclusion period, cancelled class, last day, description, file, or the reminders, lists or search settings at a time, to the
  groups that are ticked after reading what happens in each. What a group has of its own is replaced only when it is ticked.
- A warning when the completion of a course asks everybody for the activity of one group, which keeps the other people from ever
  completing the course: on the page "Groups", and right after the conditions are saved.
- The page of an activity made together with others says how many groups have none, to who may add them, and the page "Groups"
  leads to the settings of an activity whose group is not in the course.
- The room of an activity can be created later: on its page, by whoever clicks "Create the room", who becomes its
  organiser. The form has "Create the room later"; an activity whose room Google did not create, which could not
  even be saved again, and a copy that still has the room of its source have the button too. Students read that
  the room is not ready. Trying again after an answer of Google was lost finds the event that was made. New event
  "Meet room created".
- The schedule of an activity keeps one timezone, that of the person who created it, whoever edits it.
  The form names it when it differs from the reader's.
- A teacher releases or withdraws the Gemini notes of a recording from its page (web service
  `mod_googlemeet_review_recording_notes`, logged).
- The result of every question generation is recorded and shown on the page of the recording.
- `cli/probe_recording_sources.php`: a read-only probe that, for the last past sessions of one
  activity, lists what the Google Calendar event attachments, the Google Meet REST API
  (recordings, transcripts, Gemini notes) and the current Drive name search each return, next to
  the stored recordings, with their Drive folders.
  The Drive name search of the sync moved, unchanged, into `client::list_drive_recordings()` so
  the probe reports exactly what the sync sees. The probe also prints the auto-sync state of the
  activity (hours setting, per-session attempts, task runs, last sync log rows).
- "Who can join without asking" (site setting `meetingaccess`, off by default), stage M10a. The organiser of an
  activity, or a site administrator, closes its Google Meet room to people who do not take part in it. The people of
  the activity are invited first, as guests of its Google Calendar event, with no e-mail and without seeing each
  other; the list follows enrolments, groups and accounts, and guests a person invited stay. While the list does not
  hold (hidden activity, no student, a restriction that is no list, the organiser gone), the room is open and the choice
  is kept. New tables `googlemeet_guestlists` and `googlemeet_guests`, new setting `meetingguestlimit`, a scheduled task
  every five minutes, and event observers. No address is stored: only a keyed hash.
- Meeting rules (site setting `meetingrules`, off by default). The organiser of an activity, or a site
  administrator, turns automatic recording, transcription and notes with Gemini on or off for its Google Meet
  room, in a new section of the form. A background task writes them with the organiser's account and reads the
  room again; a rule Google refuses is shown in the form, on the activity page and in the sync status. "Do not
  change" (the default), another room, another organiser and the deletion of the activity put back what the room
  had before, unless somebody changed it in Google. A room takes its rules from one activity. Needs the Google
  scope `meetings.space.settings` (non-sensitive): organisers who use a rule link their account again. New table
  `googlemeet_rules`.
- `cli/probe_meeting_rules.php`: a read-only probe of the settings Google Meet returns for the rooms of the
  activities.
- The recording sync looks recordings up in the Google Meet meeting records (Meet REST API
  `conferenceRecords` with their recordings, transcripts and Gemini notes) before the Drive name
  search, through the new `local\recording_locator`. A Meet recording belongs to the session whose
  window holds its start (by default from 60 minutes before the start to 180 minutes after the
  end), so a recording started early is found and a reused meeting code matches nothing outside
  the windows. Each Meet file is confirmed in Drive (not in the trash, owned by the organiser)
  before it is stored. Its notes come from the Gemini notes document Meet names (no search by
  name), its transcript from the transcript document exported as plain text, with the Drive
  caption files as the fallback. A Meet or scope error never stops the name search.
- Site settings "Where to look for recordings" (`recordingsources`: Google Meet meeting record,
  Drive search by name; both on by default) and the session window
  (`sessionwindowbefore`, `sessionwindowafter`, 0 to 720 minutes), with a per-activity override of
  both windows in the activity form (empty = site value).
- Recordings remember how they were found (`source`), the session they belong to (`sessionid`),
  the Meet conference record and the recorded span; the columns for manual linking and placement
  of later stages (`timelinked`, `placement`, `placementmanual`) are created now. First
  `db/upgrade.php` step (2026042004); backup and restore carry the new fields and remap the session.
- Class recordings and other videos of the meeting.
  A recording whose recorded span overlaps its session's scheduled time and lasts at least
  "Shortest class recording" minutes (`googlemeet/extraminutes`, 0 to 60, default 2) is a class
  recording; one made outside the schedule or shorter goes to a collapsed "Other videos of this
  meeting" list below the class recordings, in both views and outside their pages. The sync adds
  such a recording hidden from students. A recording whose span is unknown (name search) stays a
  class recording, so existing activities see no change. Teachers move a recording with "Show as a
  class recording" (which also shows it to students) or "Move to other videos" (which hides it) in
  the row's Actions menu, through the new web service `mod_googlemeet_set_recording_placement`
  (logged as `recording_updated`); the sync never recomputes a placement set by hand. A recording
  with a known span shows "Recorded 10:57–11:08 (11 min)", a bar of the scheduled and the recorded
  span, and a flag when it ran more than a minute past the scheduled end, in the list and in the
  recording page.
- "Link a recording from Drive". When the sync does not find the recording of a class, the organiser picks it
  from the videos of their own Google Drive: those saved up to two days before or after the session, those with
  a name, or the one whose link they paste. It enters as a class recording students see, its texts and its
  sharing follow as for a recording Google Meet found, and the sync leaves it as it is. Only the organiser, with
  the activity's Google account and in their own login, sees that list (web services
  `mod_googlemeet_search_drive_videos` and `mod_googlemeet_link_recording`; `recording_linked` in the logs).
  "Unlink recording" in its Actions menu undoes it (`mod_googlemeet_unlink_recording`, `recording_unlinked`): the
  file stays in Drive, the sync does not bring it back to that activity, and it can be linked again.
- Staff attendance. The course users who hold
  `mod/googlemeet:viewreports` or core's `moodle/grade:edit` (teachers, non-editing teachers, enrolled
  managers, a role that only grades) leave the student
  list of a session's attendance and get a "Staff" section above it, the organiser first, with their
  course roles, first join, last leave, minutes and minutes late against the scheduled start. Every
  viewer of the report sees the staff who attended; absent staff, and a per-staff summary under the
  sessions list (sessions attended out of those read, total minutes, average lateness), need the new
  capability `mod/googlemeet:viewstaffattendance` (editing teachers and managers by default; a site
  that already had it for managers only gets the new default on upgrade, except in a role with a
  permission of its own for it). No group fence applies to
  staff rows. The export carries the staff rows with a new "Role" column (absent staff only for that
  capability) and its first column is now "Name".
- Pairing screen: "Pair participants" on a session lists the absent students next to the
  Meet participants nobody was matched to (name, how they joined, first join, last leave, minutes);
  a teacher with `mod/googlemeet:manageattendance` pairs one of each. Below, the participants already
  matched, by name or by hand, can be unpaired or moved to another student in one step, for the namesake
  matched by mistake. Moving or undoing a match is refused when somebody else changed it meanwhile. The e-mail of the
  students is shown where the site shows it as an identity field. Every link and unlink is logged
  (`attendance_participant_linked`, `attendance_participant_unlinked`, with the student as the related
  user); a move logs both.
- Meet participants are matched by the middle and the alternate name of the profile too, still only when
  one person fits. Those names never take a match from the first and last name of somebody else, and an
  alternate name alone counts with two words or more. The staff section says how each person was matched.

### Changed

- A class before the enrolment of a student no longer counts as one they missed, unless they were in a class before it. Coming to a
  live class counts as activity of the student, as watching and practising do.
- The participation and the attendance of a session ask for an active place in the course besides the capability: a teacher whose
  enrolment was suspended no longer reads them in a course open to guests.
- The file of the viewing report writes "3 of 5" and not "3/5", which spreadsheets read as a date. For one column per class,
  download it from the map.
- README: "Google Cloud setup" is a step-by-step guide for a new administrator, followed on a new Google Cloud
  project with a real account. One link turns on the three APIs, and no permission has to be entered in Google.
- When an activity changes organiser, its older recordings stay listed. They went to the trash at the next sync,
  because the new Google account does not see the files of the other. New column `googlemeet.organisersince`.
- Changes to a Google Calendar event are sent without notifying its guests (`sendUpdates=none`).
- The attendance page starts with the class it is about, and its tables read on a phone; dates have one form in
  the hero, the schedule and the list; the class in progress is marked as live in the schedule.
- The other videos of a meeting never count as classes: progress, completion, latest class, practice,
  notices, reports and the app show class recordings only, and list the others apart. A student who
  completed the activity thanks to one is recalculated the next time completion is computed.
- A started recording says how much is left to count as viewed instead of a percentage.
- Editing a running series keeps the classes that already took place, with their recordings and
  attendance; only what is still to come is written again.
- Google Calendar leaves out holidays and cancelled dates, and an activity restored from the recycle bin
  keeps its Google Calendar event.
- Each minute of a meeting counts for one class, inside the activity's own session window; a class held
  jointly for several activities is read by each of them.
- Hidden recordings and other videos of the meeting are not sent to the AI unless a teacher asks.
- The pages take their colours from the site's theme, in light and dark mode, and their blocks share one
  width; hidden recordings stay readable.
- The form fields about finding recordings have their own section, and every help text and setting
  description says what each choice does and when to use it, in English and Brazilian Portuguese.
- Release zips and GitHub downloads now carry `lang/pt_br`, with every other language in the
  repository: many sites install straight from GitHub. The package for the Moodle plugins
  directory stays English-only and is built apart.
- A Google account seen in Meet stands for one student per activity: linking it to a student while a
  manual link or an e-mail match of another session of the activity ties it to someone else is
  refused, naming that student and the session. Later fetches follow the latest decision on that account in the
  activity (a link, an unlink, or an e-mail match), so undoing a pairing stops the automatic match;
  the memory no longer reaches the other activities of the course. A re-fetch keeps the time of each
  teacher decision, so re-reading an older session never makes its decision the latest.
- Auto-sync closes a session only when a recording assigned to that session is stored, no longer
  when the sync brought in anything for the activity (a recording of one session closed every due
  session). A session whose Meet recording Google has not saved to Drive yet stays open without
  spending an attempt for up to a day after it ends.
- The Google Meet read-only scope is requested while real attendance is on or the Google Meet
  meeting record is a recording source (`scope::requested()`); with the default sources every
  teacher who organises meetings is asked to link the Google account again, and the relink notice
  now also shows for that reason. The site's OAuth app needs Google's verification for this
  sensitive scope.
- `cli/probe_recording_sources.php` uses the activity's session windows by default and prints,
  per session, the locator's verdict (the Meet recordings the sync would store, or that it waits
  for one). Its name search files are assigned with the same windows as the sync.
- The Drive sync moves a recording to the activity trash only when Drive confirms its file is gone
  (404 or in the Drive trash), no longer whenever the name search did not return it; any other
  answer keeps the recording. It now also runs when the search finds nothing, so a deleted file is
  trashed in that case too.

### Fixed

- A recording a student marked as viewed read "Viewed" to them and "Not viewed" in the viewing report. The report and
  its download now say that the student marked it, and still count only measured viewing time.
- The download of the viewing report printed a started recording as a number that looked like a percentage of the video.
  It now says, like the page, "Started" and the minutes left to count as viewed.
- The times of the attendance read "19:00 PM" in Brazilian Portuguese. They are now written as in the rest of the plugin.
- The sync status page printed the status of a stuck AI analysis in English, as it is stored.
- Reading the attendance of a class again about 30 days later could delete people from it: Google deletes the meetings of a class
  one by one, and whoever was only in the first one was dropped. The attendance read before is kept, and the page says so.
- A course reset that moves the dates and keeps the attendance left the join and leave times on the old days, so the
  minutes late of the staff were counted from another date.
- A recording Google was still preparing was announced as "No recordings found", or as "already up to date" with nothing on
  the page. The result of the sync now says that it is on its way and to sync again in a few minutes.
- The transcript read from a Gemini notes document began with the notes, since Google now writes the title of the meeting
  before the word "Transcript". Only what was said is stored. A recording linked by hand or found by its name now takes
  the transcript of that document too, and a meeting where nobody spoke has none.
- Gemini notes in Portuguese ended with Google's own advertising and with the date of the transcript.
- New recordings of an account that also has the old "Meet Recordings" folder were not found by name: Google now saves them
  in "Google Meet", one folder per meeting. The Drive of such an account is searched whole.
- A new activity was offered a class of zero minutes at midnight. The form now offers one hour from the next full hour, or
  the next day from 8:00 to 9:00 late in the evening, and "Repeat until" starts at that day.
- When Google Meet refuses to close a room, the form now says that the organiser's Google account may not offer it, as is
  the case of personal accounts; the help of the choice and the site setting say so too.
- The setting "OAuth service", the error for a Google API that is off and the notice to administrators name the three APIs
  to turn on as Google's console does.
- `cli/probe_recording_sources.php` left out a session about to start, and so reported its early recording as outside every
  session.
- The settings form did not show why it refused a series of sessions longer than a year.
- A course imported twice into another one, or a backup restored over its own course, mixed or lost the sets of activities for
  groups. The activities that come together are now a set of their own.
- The meeting rules of the activity of a group disappeared, without a word, in a copy of the course. They wait for the new room.
- An activity whose group did not come with a restore was said to have had its group deleted.
- The viewing report and the attendance listed every student of the course in an activity restricted to a
  group, a grouping or a profile, so the others were always absent. They list whom the restrictions let in;
  a visitor who joined a class is still shown as present, and "Pair participants" offers the other students of
  the course under a heading of their own.
- For keyboard and screen reader users: countdowns are no longer read aloud every second, focus stays on
  something useful after each action, renaming has Save and Cancel and loses nothing, and the start, the end and
  the failure of a sync or an AI request are announced. Hidden recordings say so in the cards too.
- "Not this student" lasts for people who join without a Google account too, and attendance is no longer
  read with the account of an organiser who left the course.
- An activity restored from the recycle bin keeps its organiser with its Google Calendar event, and changing
  the organiser unlinks the event of the previous one.
- Analysing a transcript no longer replaces an analysis saved after the form was opened, and a class
  restored from the trash is analysed like a new one.
- A recording put in the trash or deleted for good by a person came back at the next sync, visible.
- Auto-sync closed a class on any short clip of its meeting, spent its attempts on a Google outage, announced
  old classes when it was switched on and repeated the announcement after a manual sync. It now waits for the
  class recording, waits out an outage, leaves alone classes over 14 days old, announces once, and says what is
  wrong when the problem is the organiser's account.
- Google's error answers were stored as the transcript or the notes of a recording; those already stored are
  emptied. Notes and transcripts that arrive later are looked for during 14 days.
- A file is assigned to the class during which it was recorded, not to the one nearest to when Google saved it,
  and the original title of the event is searched as the sync panel says.
- The viewing report was an error page, or showed `[[hidden]]`, as soon as an activity had a hidden
  recording.
- The last class of a series was lost after a clock change when it lasted an hour or less; a fortnightly
  series could count its weeks from the wrong one.
- Unlinking a Google account that was matched by name to the wrong student lasted one session only;
  linking Google again now brings back the attendance of the last 7 days that had failed; a failed read is
  tried again instead of estimated.
- "Transcribe from the video" never received the file, and its automatic retry forgot the choice.
- A failed question generation left the button waiting for weeks and could repeat paid requests; it ends,
  says why and can be asked again. A practice session no longer costs one query per question, and an
  edited question counts once.
- A late AI answer could fill the form of another recording, and a save made before the content had
  loaded erased it.
- A 90-minute class was shown as 2 hours; Brazilian Portuguese calendar events were called
  "… está agendado para".
- Erased attendance, notes and transcripts are not read again from Google, exports carry every declared
  column, and the plugin's preferences go when it is uninstalled.
- The Drive name search gave an activity the recordings of any activity whose name starts with
  its own ("Bate-papo Moodle" took "Bate-papo Moodle 2 - ... - Recording"). The activity name must
  now stand whole: not inside a word, and followed by "(", "-", the file extension or the end.
- The "Sync with Google Drive" button rendered as plain text: it passed `true` where core's
  `single_button` takes its type, which became the class `btn-1`; it is a primary button again.
- Short dates read "Qua.. 21 Out" on a pt_BR site: the plugin's date formats add a dot after the
  abbreviated weekday and month, and the locale's abbreviations already end in one. Every short
  weekday/month date now goes through `recording_format::short_date()`, which collapses the dots.
- Saving the settings of an existing activity failed with "Call to undefined function
  question_get_default_category()": core creates the module's question category right after
  `update_instance` for a module with `FEATURE_USES_QUESTIONS` and does not load `questionlib.php`
  itself (it is loaded only when the course settings navigation was built earlier in the request,
  which is why the Behat run and the PHPUnit suite never hit it). The add and update callbacks now
  load it. The data was already saved when the error appeared.

### Removed

- A template nothing rendered and two images.
- The settings `multieventdateexpanded`, `roomurlexpanded` and `notificationexpanded`, which had no
  effect, unused strings, `phpunit.xml` and `LICENSE.md` (a copy of `LICENSE`).

## [v5.2-r2] - 2026-10-23

Version `2026042001`, brought to the Moodle plugins directory submission guidelines.

### Fixed

- The recordings layout preference (`mod_googlemeet_recordings_view`, cards or list) is declared
  in the privacy metadata and exported with a data request; before, it was written but never
  declared or exported.
- Five stylesheet selectors applied outside the plugin's own markup: `.recording-name-text`, the
  row-action focus outlines and the date-selector calendar icons (`#id_eventdate_calendar`,
  `#id_eventenddate_calendar`, which matched the same ids in any other activity's form). They are
  now scoped to the recordings panel, the recording page and the activity form.
- Language files hold literal strings only: twelve strings built by concatenation (an apostrophe,
  blank lines) in `lang/en`, `lang/es` and `lang/pt_br` are plain literals with the same text.
- PHP 8.1+ deprecation "json_decode(): Passing null to parameter #1" when editing an activity
  saved without recurrence (`googlemeet.days` is NULL), when reading an AI analysis still being
  processed (the `get_ai_analysis` web service), and when listing or opening a recording whose
  completed analysis has no key points or topics.

### Added

- `LICENSE` (the GPL v3 text, a copy of `COPYING.txt`) in the release package.
- `tests/marketplace_readiness_test.php`, which pins the directory's file-level rules (licence
  files, English-only package, data-only lang files, README naming every table and capability,
  per-plugin settings, scoped CSS, boilerplate), and `mutations/gates.conf` for the new guards.
- README sections "Settings", "External services" (what each Google API receives, the
  credentials it needs and what stops without them), "Data stored" (every table, what it keeps and
  until when, what a data request exports and deletes) and "Translations".

### Changed

- Only English ships: `lang/pt_br` and `lang/es` stay in the repository but are export-ignored
  and leave the release package. The moodle.org entry and the AMOS component belong to upstream,
  so sites in Brazilian Portuguese or Spanish see this fork's own strings in English until AMOS
  carries them.

## [v5.2-r1] - 2026-10-13

First release of this fork, version `2026042000`, for Moodle 5.2 and 5.3
(`requires = 2026042000`, `supported = [502, 503]`). It supports **clean installs only**: there is
no upgrade path from the upstream plugin or from earlier builds of this fork, and a site running
the upstream `mod_googlemeet` must uninstall it first (same component name; uninstalling deletes
its data).

### Added

- Organiser identity: the Moodle user who owns the organiser Google account is recorded in
  `googlemeet.creatoruserid`, and every background task that acts as the organiser (auto-sync,
  recording enrichment, Calendar updates and deletions, attendance fetch) and the attendance pages
  use that id. An activity without one falls back to the single active user with the organiser
  e-mail, without writing it back.
- Capability `mod/googlemeet:manageattendance` (editing teachers and managers, `RISK_PERSONAL`) for
  linking and unlinking Meet participants and refetching a session; viewing and downloading the
  attendance still need `mod/googlemeet:viewreports`.
- `googlemeet_recording_progress.markedviewed`: "Mark as viewed" shows a recording as viewed to the
  student without counting towards completion.
- Events for teacher writes: recording updated, trashed, restored and deleted; AI analysis updated
  and reviewed; sync requested; practice questions changed. A request that writes nothing logs
  nothing.
  "Delete all recordings" logs one summary event (`recordings_bulk_trashed`, with the count)
  instead of one event per recording.
- Indexes for the cron queries that scan every activity: `googlemeet_events(eventdate)`,
  `googlemeet_recordings(deleted, trashreason, timedeleted)` and
  `googlemeet_ai_analysis(status, nextretry)`.
- Tests: a privacy provider test over every user-linked table with `component_is_compliant()`, web
  service tests through `call_external_function()`, and the first `@javascript` Behat coverage
  (recording page, AI panel and question review, recordings list, practice session).
  Later Behat scenarios cover the live-class countdowns and room button, and the chapter link copy
  feedback with the clipboard accepted and refused.
- `COPYING.txt`, CI on the moodle-an-hochschulen reusable workflow (5.3 full matrix, 5.2 one
  database) with zero-warning gates, and the fleet's coding-standard and release-hygiene files.

### Changed

- Requires Moodle 5.2 and supports 5.2 and 5.3; Moodle 5.1 and older are not supported. Releases
  are named `v5.2-r<N>` and published on GitHub only.
- Who may name the organiser: on add, edit and restore the organiser e-mail must be the acting
  user's own (linked Google account or Moodle e-mail) unless they hold `moodle/site:config`. A
  restore keeps a mapped organiser only for that user or an administrator; otherwise it blanks the
  e-mail and turns auto-sync off.
- Capabilities: queueing question generation and `analyze_transcript` (paid Gemini calls) also need
  `mod/googlemeet:generateai`; the manual Drive sync and its status poll also need
  `mod/googlemeet:syncgoogledrive`. `editrecording` is flagged `RISK_XSS`, `generateai`
  `RISK_PERSONAL` and `removerecording` `RISK_DATALOSS`. Buttons are hidden from users who lack
  the capability.
- Guests can view the activity and enter the room but write nothing under the shared guest account
  (progress, practice answers, room-entry log).
- Completion: `completed` means measured viewing time only. Heartbeats credit at most the real time
  elapsed since the last accepted one, so bursts of calls or a second tab add nothing.
- Group fences: in separate-groups mode the teacher report and the attendance report show a user
  without "Access all groups" only the members of their own groups.
  The attendance session list's matched and participant counts cover the same participants the
  viewer is shown. A manager limited to their own groups may still refetch any session: sessions
  belong to the activity, and a refetch keeps every teacher's manual links and unlinks.
- Session days (cancelled dates, holidays, "Today", reminders, auto-sync) are read in the site's
  default timezone for every viewer and for cron, and the form pickers save the day the editor
  picked.
- Web services: the question actions no longer take a `sesskey` argument (core checks the session
  key of every AJAX request, and the argument kept token clients and the Moodle app out);
  plain-text returns are typed and run through `format_string()`; every function reads its
  validated parameters.
- Outbound calls: the Gemini File API upload goes through Moodle's HTTP client (site proxy,
  blocked hosts and ports, no redirects, upload URL limited to https on
  generativelanguage.googleapis.com); `yt-dlp` runs without a shell, only for an https
  `drive.google.com` link, and is killed after two minutes; the File API status poll backs off
  and waits out a 429 or 503.
- Backup and restore: only completed AI analyses are copied, so a course copy never queues its own
  paid Gemini run.
- Course reset with a new start date moves the session dates, holiday periods, cancelled dates
  and the sessions' Moodle calendar events, as restore does, re-opens auto-sync and attendance
  fetching for sessions moved into the future, and queues an update of each activity's Google
  Calendar event (cron applies it as the organiser).
- Links from the recordings list into a recording keep the search and topic filter, and the
  recording's back, previous and next links return to the same filtered list.
- The AI retry back-off table holds only reachable entries (2 h, 4 h, 8 h), and one shared clamp
  limits the requested question count (task, prompt and audit event).
- Privacy: reminders of one activity are exported together; deleting an activity's data removes
  its AI analyses whole, its sync log and its attendance fetch state; unmatched Meet participants,
  the sync log message (e-mail addresses stored masked) and every attendance column are declared.
- Code: the logic of `lib.php` and `locallib.php` moved to autoloaded classes under
  `classes/local/` and `classes/output/` with the same behaviour; pages render through Mustache
  templates instead of `html_writer`; the JavaScript uses the DOM API and Bootstrap 5 instead of
  jQuery; the per-user progress summary uses a request cache.
- Language packs sorted, every string requested by its literal id, and the Brazilian Portuguese
  pack completed.

### Fixed

- Deleting the activity on Moodle 5.2 and 5.3 deletes its Google Calendar event again.
- The join button accepts a stored Meet URL only in the exact form the activity form saves; the
  room code rule is shared by the form, the join button and the view page.
- Students no longer receive the stored error text of a failed AI analysis, unreviewed or
  in-progress AI content, or the analysis of a hidden recording.
- Names with `&` or `<` are no longer escaped twice in the practice session, the progress report,
  the Moodle app pages, the review panel and the OAuth issuer select.
- The recordings list's sort toggle, page links, search and topic filters keep their parameters
  (once each, encoded).
- The practice "Review missed questions (n)" and live score labels show their number; practice
  counts read only the latest version of each question bank entry, and a newer draft hides the
  older published version until it is published.
- "Generating questions" shows only for the recording whose generation is queued.
- A restored session's attendance shows its real matched and participant counts.
- Video analysis downloads read the Drive file id only from drive.google.com links, URL-encode the
  confirm token, stop at 2 GB and fail when cut short instead of uploading a truncated video.
- An analysis that hits a PHP error is marked failed instead of staying "processing"; an analysis
  without a detected language is no longer stored as Spanish.
- A failed manual sync reports a stable message instead of the raw exception text. It has its own
  string instead of the generic core server error.
- Publishing an AI summary logs its event once even when two requests publish at the same time.
- Recording materials that a browser would run as a page (HTML, XHTML, SVG, XML) are always sent as
  downloads.
- The Google logout on the activity settings page needs its session key.
- "Delete all recordings" trashes the recordings it listed, by id.
- SubRip (`.srt`) transcripts are used; holiday rows added with "Add" follow the recurrence switch;
  room URLs are rebuilt on `meet.google.com` from their code.
- `install.xml` no longer declares an empty-string default on a `NOT NULL` column.
- Silent AJAX failures show the standard error dialog; badges state their text colour.

### Removed

- `db/upgrade.php` and `db/upgradelib.php`, with every code path that only served rows written by
  earlier versions (the trash timestamp fix-up, enrichment and notification tasks queued without
  recording ids).
- `.github/workflows/moodle-release.yml`: it published to the moodle.org entry of
  `mod_googlemeet`, which belongs to the upstream project.
- `locallib.php`, the empty `db/install.php`, dead functions and methods, and unused or misspelt
  strings.
- `gemini_client::analyze_video()` and `generate_summary()`, which had no caller, with the prompt
  and parse helpers only they used.

This fork started from upstream release 2.30.1 of
[hyukudan/moodle-mod_googlemeet](https://github.com/hyukudan/moodle-mod_googlemeet), itself a fork
of [ronefel/moodle-mod_googlemeet](https://github.com/ronefel/moodle-mod_googlemeet) by Rone Santos.
