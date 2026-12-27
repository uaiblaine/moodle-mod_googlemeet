moodle-mod_googlemeet
=====================

[![Moodle Plugin CI](https://github.com/uaiblaine/moodle-mod_googlemeet/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/uaiblaine/moodle-mod_googlemeet/actions/workflows/ci.yml?query=branch%3Amain)

Schedule Google Meet™ rooms from Moodle and turn the recordings into study material.

Google Meet for Moodle is an activity module. A teacher creates the activity, and the plugin
creates the Google Calendar event that carries the Meet room in the teacher's linked Google
account, lists the sessions (one-off or recurring, with holidays and cancelled dates), reminds the
participants and shows an "Enter room" button shortly before each session.

After a session the plugin finds the recording, through the Google Meet meeting record and a search
in the organiser's Google Drive, and gives each recording its own page: embedded player, transcript, "Notes by Gemini", materials, viewing progress
and, optionally, an analysis by the Google Gemini API (summary, key points, topics, timestamped
chapters and practice questions published to the course question bank after a teacher review).
Attendance can be read from the Google Meet REST API.

The plugin keeps its own tables for sessions, recordings, AI analyses, viewing progress, practice
answers and attendance, and uses core subsystems for the rest: the OAuth 2 issuer for Google, the
question bank for practice questions, the message API for notifications and custom completion
rules.

This repository is a fork that diverged for good from its upstream (see [Credits](#credits)). It
keeps the component name `mod_googlemeet` and supports **clean installs only**: there is no
upgrade path from the upstream plugin or from earlier builds of this fork. A site that runs the
upstream `mod_googlemeet` must uninstall it first (*Site administration > Plugins > Plugins
overview*); uninstalling deletes every Google Meet activity and its data, so back up what you need
before.


Requirements
------------

- Moodle 5.2 or later (tested up to Moodle 5.3)
- PHP 8.3 or later (the Moodle 5.2 minimum)
- A Google account (Google Workspace recommended) that organises the meetings and owns the
  recordings, and a Google Cloud project with an OAuth 2.0 client (see
  [Google Cloud setup](#google-cloud-setup))
- Moodle cron running every minute: the Drive sync, Calendar updates and AI analyses run as
  background tasks
- Optional: a Gemini API key (AI features) and [yt-dlp](https://github.com/yt-dlp/yt-dlp) (fast
  subtitle extraction)


Installation
------------

Install the plugin like any other plugin to folder `/mod/googlemeet`.

See http://docs.moodle.org/en/Installing_plugins for details on installing
Moodle plugins.

After installation, follow [Google Cloud setup](#google-cloud-setup). Until the Google service is
selected in the plugin settings, teachers cannot link a Google account and no room can be created. The AI features stay off until
an administrator enables them and enters a Gemini API key.


Usage
-----

### Google Cloud setup

An administrator does this once per site. The site needs an `https` address.

**1. Create the project and turn on the APIs**

1. [Create a project](https://console.cloud.google.com/projectcreate) in Google Cloud. It needs no billing.
2. Open [this page](https://console.cloud.google.com/flows/enableapi?apiid=calendar-json.googleapis.com,drive.googleapis.com,meet.googleapis.com).
   Choose your new project at the top, here and on every page below. Then click **Next** and **Enable**.
   It turns on the Google Calendar API, the Google Drive API and the Google Meet API.

**2. Describe the app**

1. Open [Google Auth Platform](https://console.cloud.google.com/auth/overview) and click **Get started**.
2. **App Information**: the name of your site, which teachers see when they link their account, and a support e-mail.
3. **Audience**: who can link an account.
   - **Internal**: only accounts of your Google Workspace organisation. Choose it if all your teachers have one:
     no list of users, no verification by Google. It is greyed out without an organisation.
   - **External**: any Google account, but only the test users you list until you publish the app (part 6).

   The same choice decides who can connect the Google account they use in Google Meet, for the
   [attendance](#how-the-attendance-tells-people-apart). With **Internal**, only accounts of your organisation: a student
   cannot connect a personal one. With **External**, before you publish, Google may accept only the test users. A school
   account of somebody under 18 needs the administrator of the Google Workspace to allow the app first.
4. **Contact Information**: your e-mail. Then tick the policy, click **Continue** and **Create**.
5. Only with **External**: open **Audience** and, under **Test users**, click **Add users**. Type your own Google
   account and each teacher's, pressing Enter after each one. Save, and check that they are in the list.

Leave **Data Access** as it is.

**3. Create the client**

1. Open **Clients**, click **Create client** and choose **Web application**.
2. Under **Authorized redirect URIs**, click **Add URI** and enter the web address of your Moodle followed by
   `/admin/oauth2callback.php`, for example `https://moodle.example.com/admin/oauth2callback.php`.
3. Click **Create** and keep the window open: Google shows the **Client secret** only this time.

**4. Connect Moodle**

1. Go to *Site administration > Server > OAuth 2 services* and, beside **Create new service**, click **Google**.
2. Paste the **Client ID** and the **Client secret**.
3. In **This service will be used**, choose **Internal services only**. Otherwise Google also becomes a way to log
   in to your site.
4. Click **Save changes**. The cross under **System account connected** is normal: each teacher uses their own account.
5. Go to *Site administration > Plugins > Activity modules > Google Meet™ for Moodle*, choose **Google** in
   **OAuth service** (`issuerid`) and save.

**5. Create the first room**

1. In a course, add a Google Meet™ for Moodle activity and click **Log in to your Google account**.
2. If Google warns that it has not verified the app, continue. Allow every permission. Your account then shows at the
   top of the form.
3. Fill in the name, the date and the times, and click **Save and display**. The page shows the class with a button to
   join it, and the event is in your Google Calendar.

Each teacher links their own account in the same way. The account that creates the activity is its organiser: the
recordings are searched for in its Drive.

**6. Publish the app (only with External)**

Until you publish, only the test users can link their account, and each link ends after 7 days. To lift both, click
**Publish app** in **Audience**; Google enables it once the **Branding** page is complete. After that, at most 100
accounts can link until Google verifies the app, which it asks for because the plugin reads the teacher's Drive.

If something goes wrong:

| What you see | What to do |
|---|---|
| "Error 400: redirect_uri_mismatch" | Correct the address in **Authorized redirect URIs** (part 3). |
| "Error 403: access_denied" | Check that the account is in **Test users** (part 2). |
| The Google service does not save in Moodle | Fill in both **Client ID** and **Client secret** (part 4). |

#### Permissions the plugin asks for

This is for reference; there is nothing to set up here.

Scopes requested, in addition to the basic `openid profile email` of the Moodle Google issuer:

| Scope | Why |
|---|---|
| `https://www.googleapis.com/auth/drive` | Find the recordings, transcripts and notes in the organiser's Drive (Meet creates them, not this app, so a narrower scope cannot see them), download transcripts, and grant link sharing on recordings. |
| `https://www.googleapis.com/auth/calendar.events` | Create the meeting event with its Meet room, and update or delete it when the activity changes. With `meetingaccess` on, also invite the people of the activity to it. |
| `https://www.googleapis.com/auth/meetings.space.readonly` | Read the meeting records of the organiser: which recordings, transcripts and notes each meeting had and, with attendance on, its participants. Requested while `recordingsources` includes the Google Meet meeting record (**on by default**) or `attendanceenabled` is on. |
| `https://www.googleapis.com/auth/meetings.space.settings` | Change automatic recording, transcription and notes in the organiser's rooms, and who joins without asking. Requested only while `meetingrules` or `meetingaccess` is on (both **off by default**), and until every room the plugin closed is open again. |

Google classes `drive` as restricted, `calendar.events` and `meetings.space.readonly` as sensitive, and
`meetings.space.settings` as non-sensitive.

A Google account linked before the Meet scope was requested does not have it. Its owner sees a notice
asking to unlink and link the account again; until then the sync finds that account's recordings by
file name only, and attendance is not read.

### Live sessions

- The activity form creates a Google Meet room and Calendar event in the calendar of the
  teacher's linked Google account, or leaves the room for later. An activity without a room (left for later,
  or Google failed), and a copy that still has the room of its source, show a button on their page: whoever
  clicks it creates the room with their own Google account and becomes the organiser. It takes
  `mod/googlemeet:syncgoogledrive` (in the activity of a group, `mod/googlemeet:holdroom` is enough for a member
  of it), and is for the organiser when the activity already names one.
- One activity per group, where each group has its own class: "Who this activity is for" names everybody in the
  course or one of its groups. See [One activity per group](#one-activity-per-group).
- One-off or recurring sessions (daily or weekly), exclusion periods (holidays) and cancelled
  dates with a reason. Each activity keeps the timezone of its schedule, so a teacher in another
  timezone can edit it without moving the sessions; every viewer sees the times in their own.
- "Join the live class" button active shortly before each session, upcoming-sessions block, Moodle calendar
  events with a "Go to classroom" action, and an "Add to my calendar" link (`.ics` file and Google
  Calendar template).
- E-mail, popup and Moodle app push reminders before each session: `minutesbefore` and an optional
  early reminder `notifyhoursbefore` hours before.
- Edits to the name, dates or recurrence are pushed to the Google Calendar event in the background.
- Optional meeting rules (`meetingrules`, off by default): the organiser, or a site administrator, turns
  automatic recording, transcription and notes with Gemini on or off for the room, in the activity form.
  They start when the organiser or a co-host joins. A background task writes them with the organiser's
  account and reads the room again, so the form shows what is in force; a rule Google refuses (an
  edition or a licence without it) is shown there, on the activity page and in the sync status. "Do not
  change", another room, another organiser and the deletion of the activity put back what the room had
  before, unless somebody changed it in Google meanwhile; a room that cannot be put back is named in the sync
  status. A copy that keeps the room of its original has no rules. One that is left without a room (the activity of a group
  in a copy of the course) keeps them waiting, shown to whoever creates its room. A room takes rules from one activity only.
  Saving the form again retries a rule that is not in force.
- Optional "Who can join without asking" (`meetingaccess`, off by default): the organiser, or a site
  administrator, closes the room to people who do not take part in the activity; they have to ask to join.
  The people of the activity are invited first, as guests of its Google Calendar event, with the Google
  account they linked in Moodle or with their Moodle e-mail: active enrolments that can open the activity,
  staff first, up to `meetingguestlimit`. They get no e-mail and do not see each other, and the class shows in
  their Google Calendar. The page tells each person which account was invited. The list follows enrolments, groups
  and accounts within minutes, and is compared once a day and before each class. Guests a person invited in
  Google are never touched. The room opens again, with the choice kept, while the activity is hidden, has no
  student or has a restriction that is no list of people (role, cohort, another plugin, alternatives with
  dates), when the organiser leaves the course, when the event is gone and a week after the last class.
- Optional attendance read from the Google Meet REST API (`attendanceenabled`, off by default),
  with the attendance of each session and its CSV/XLSX export.
  Beside it, when each person listed first clicked to join in Moodle, read from the site's log: it helps to see who tried
  and is not in the meeting. The plugin stores nothing for it, so it lasts as long as the log.
  Google Meet names whoever joined by a name and by the id of their Google account, never by an e-mail, and the page says how
  each person was told (see [How the attendance tells people apart](#how-the-attendance-tells-people-apart)).

### How the attendance tells people apart

Google Meet knows a person by the id of their Google account, and Moodle by their Moodle account. In this order, a participant is:

1. whoever a teacher linked by hand to that account in the activity. "Not this student" counts too, and holds for every class of it;
2. the organiser, by the account that reads the meeting;
3. whoever proved that the account is theirs: they connected it, or logged in to Moodle with it;
4. the only person of the activity with that name. Without the ones above, this is all there is.

**Connecting an account.** Under the join button of an activity with attendance, each person reads by which account they are
recognised, or how to connect one. They choose it at Google and confirm that nobody else uses it. It is needed once for the whole
site, one person may connect several, and it is not a way to log in. The same page, also in the person's profile, removes it. It needs
the service of the plugin (`issuerid`) to be Google's, and attendance on (`attendanceenabled`). It asks Google only who the person is.

**Logging in to Moodle with Google** through core's login teaches the account too, by any Google service of the site, while
`attendanceenabled` is on and the plugin's service is Google's. The login plugin `auth_loginsteps` (optional, Moodle 5.3) keeps
this record of whoever logs in or links an account there, and is asked for it.

- An account that two people claim identifies neither. Whoever connects an account another person has is refused without being told
  who that is; the site's log names who has it.
- The person gets a notification when an account is connected to them, in case somebody else sat at their session.
- Whoever may edit accounts (`moodle/user:update`) opens the page from a person's profile and can remove an account, never connect one.
- A new account also finds the person in the classes already read where nobody was recognised. Removing one changes no class already read.
- An e-mail address, in a profile or anywhere else, never marks anybody present.

### One activity per group

An activity for a group is closed to everybody else: the page, the room, the recordings, the practice, the participation, the
attendance, the notices, the app and the services. Only the members of the group enter, and whoever sees all groups
(`moodle/site:accessallgroups`). An access restriction does not do this, because core lets every teacher of the course past
restrictions.

- **The teacher of the group.** A non-editing teacher who is in the group creates its room with their own Google account,
  syncs its recordings and sets its meeting rules on the page "Room settings". They do not hide or delete recordings nor
  correct attendance. Choose "Create the room later" for them: a room an editing teacher creates stays in the account of the
  editing teacher, who then does all of this.
- **Guests.** With "Who can join without asking" the group is invited, its teachers included. The organiser chooses whether
  the teachers who see all groups are invited too.
- **What happens in it stays with the group.** After the first class, recording or attendance the group no longer changes. Before
  that it can, as long as the organiser of the room may enter the new group.
- **A room is of one group.** Two activities for different people cannot have one room. A copy given another group, and a group
  restored into another course, start without a room and without an organiser.
- **A group that is gone.** When the group is deleted, or does not come with a restore, only who sees all groups enters, until
  they choose again. A room that was closed stays closed, and its guests leave the event.
- **Names.** One teacher often has the recordings of several groups in one Drive. A file found by its name goes to the activity with
  the longest name or filter in it, and a name two groups share finds nothing by itself. The meeting records of the room, on by
  default, do not depend on names. Give each activity a name of its own, for example "Class · Morning".

**All the groups at once.** Make the activity of the first group in the usual form and open its page "Groups". It is for whoever
sees all groups, and shows the activity, the next class, the room and the last recording of each group. "Add activities for
these groups" offers a section for each group without an activity, filled in with the name and the class times of the first one
to be changed. It takes `moodle/course:manageactivities` and `moodle/site:accessallgroups` in the course.

- **What is copied:** the description, the files, the notices, the access restrictions (one that names the first group names the
  new one), the completion rules, the holiday periods and the meeting rules. Never the room, its organiser, the recordings, the
  attendance or the cancelled classes.
- **The rooms come later.** Whoever creates each one is its organiser: the teacher of the group in the activity, or the person who
  coordinates, with one click for each group on the page "Groups". The copied meeting rules are shown beside the button and
  start with the room.
- **A group that appears later** is listed there without an activity, and is added in the same way. An activity for everybody can be
  the first one too: it stays open to everybody.
- **A change during the term** goes from one activity to the others with "Apply a change to the other groups", on the page "Groups": an
  exclusion period (also taken out), a cancelled class, "Repeat until", the description, a file for students (also taken out), the
  reminders, the lists of the page and the search for recordings. The page lists only what differs. One change is chosen at a
  time, and before anything is saved it shows what happens in each activity, with the classes that leave or enter. A group is
  ticked already only where nothing of its own is replaced. Names, times, rooms, meeting rules, attendance, completion
  and access restrictions are changed in each activity. It takes `moodle/course:manageactivities` in each activity and
  `moodle/site:accessallgroups`. Classes already held, recordings and attendance stay; an event in Google Calendar is updated in the
  account of its organiser, without a message to anybody.
- **When something fails,** the activities already added stay, and sending the table again adds only the missing ones.
- A copy of one activity, or of a section, does not belong to the others. The activities of a copied or imported course are a set of their own,
  each time another one.
- **A group that has none** is counted beside the link to that page, in the activity, for whoever may add activities, once two
  or more were made together.
- **The completion of the course.** Core asks everybody for every activity selected in "Course completion", also for one they can
  never enter. The page "Groups", and the next page after those conditions are saved, name the activities of groups that keep
  other people from completing the course, and say what to select. Nothing is changed by itself.

Known limits:

- A teacher of another group still reads the name of the activity on the course page, and in the course index a link that
  leads to a refusal. The description is not shown to them.
- Core's own course reports (logs, activity completion, participation) follow the rules of core, not the group.
- An editing teacher who does not see all groups cannot open the activity of another group, but can still delete or copy it
  from the course page, or join the group.
- Deleting the activity of a group frees its name: another activity of the same organiser, whose shorter name is also in the
  file name, may then take its files from the Drive.
- Absences follow the group as it is today: somebody who joins in week 8 is absent from weeks 1 to 7.
- A file shared "anyone with the link" (`makerecordingspublic`) opens for whoever has its link, and an old link of the room still
  leads to its door.
- A course completion that asks for the activities of the groups works for everybody only when they are the only activities
  selected, one for each group, with "ANY selected activities to be completed", and everybody is in a group. Beside other
  activities, leave them out.

### Recordings

- Manual or automatic sync. The automatic one starts `autosynchours_default` hours after a session
  ends (4 by default, changed per activity) and tries up to `maxsyncattempts` times,
  `syncretryinterval` seconds apart. When it gives up, the teachers get one alert. A recording Google
  Meet is still saving, or a Google outage, does not use up an attempt. The manual sync works only
  for the organiser's Google account.
- Recordings are found in two ways, both on by default (`recordingsources`):
  1. **The Google Meet meeting record** of the room: the recordings Google says each meeting had,
     whatever their file names. A recording belongs to the session it started nearest to, within
     `sessionwindowbefore` minutes before the start and `sessionwindowafter` minutes after the end (60
     and 180 by default; an activity can set its own). Sessions of the last 31 days are looked up.
  2. **A search by name** in the organiser's Drive: videos they own whose name contains the meeting
     code, the activity name or the activity's "Recording name filter". The filter adds files to
     the search; it never leaves any out.
- **Link a recording from Drive**: when neither way finds a video, the organiser chooses it from their own
  Google Drive, in the sync panel of the activity: by the days of the session, by name, or by pasting its
  link. Only the organiser sees that list, with the Google account of the activity and in their own login.
  Students see the recording at once, and it is shared as any other; the sync never changes its session.
  "Unlink recording" takes it out for good, with its AI analysis, progress and materials; the file stays in
  Drive, can be linked again, and is not brought back to that activity by the sync.
- Both automatic ways run with the organiser's account, so only the organiser or a site administrator can
  change the room URL and the name filter. Anybody who can edit the activity can rename it, but files
  found only through a name neither of them saved arrive hidden and are not shared.
- **Other videos of this meeting**: a recording made wholly outside the scheduled time, or shorter
  than `extraminutes` minutes (2 by default), is listed apart and hidden from students. A teacher can
  show it, or turn it into a class recording. Other videos never count as classes: not in progress,
  completion, practice or the reports.
- List or card view, search (title, topics, summary; notes and transcript for teachers), topic
  filter, pagination, show or hide per recording, and rename.
- A trash with restore. A recording a person trashed or deleted never comes back through a sync, and
  trashed ones are deleted for good after `trashretentiondays` days. A recording whose Drive file is
  gone goes to the trash by itself, comes back if the file does, and is never deleted automatically. After a
  change of organiser the older recordings stay listed: the new account cannot see whether their files are gone.
- Series without new recordings for `stalerecurrence_weeks` weeks are reported to administrators.
- "Notes by Gemini" documents generated by Google Meet are imported, without the transcript they
  carry, and shown in a Notes tab. With `requireaireview` on (default) students see them only after a
  teacher releases them; teachers always see them. Students never see the raw transcript of a class.
- Per-recording page: embedded Drive player, chapters and clickable timestamps, summary, key-points
  checklist, transcript, notes, materials (file attachments) and practice questions, with
  previous and next navigation.
- "Participation" (`participation.php`), what each student did live and in the recordings, for teachers. The students, with
  the classes each one followed "live or by the recording", who missed the last three and who did nothing for 14 days; a map of
  students by classes; one student class by class; the classes, with who came and what is left to resolve; the practice
  questions most got wrong; and the staff. Every table is filtered, searched and sorted on the server, has columns to choose,
  and downloads what it shows (CSV, XLSX and the other data formats of the site; each download is in the log). A class whose
  attendance was not read is nobody's absence, and neither is one before the student's enrolment. Less than half of a class
  counts and is drawn "In part". It lists the students whom the access restrictions of the activity let in, and in separate
  groups a teacher has only their own.
- Per-student viewing progress, and custom completion rules (watch N recordings, watch X % of the recordings, answer N practice
  questions). A class counts as watched after its page was open and in view for 8 minutes, or for 60 %
  of the recording when that is less. "Mark as viewed" shows a recording as viewed to the student but
  never counts towards completion; only measured viewing time does. The participation says which recordings a
  student marked, outside its figures.
- Optional "new recording available" notifications that learners subscribe to.

**Recording sharing.** With `makerecordingspublic` on (default), a recording is shared on Drive as
"anyone with the link can view" when students can see it, so that enrolled students, who are not the
Drive owner, can play the embedded video. While it is shared, anyone who obtains the link can watch it
without logging in to Moodle. Hidden recordings, the other videos of a meeting and recordings in the
trash are not shared. When no visible recording needs the file any more, the plugin takes back the
sharing it gave; sharing that a person gave in Drive is left alone. With the setting off nothing is
shared, and only Google accounts with explicit access (normally just the organiser) can play the
recordings.

### AI features (Google Gemini, optional)

1. Get an API key from [Google AI Studio](https://aistudio.google.com/app/apikey).
2. In the plugin settings enable AI (`enableai`), paste the key (`geminiapikey`) and choose a model
   (`aimodel`, default `gemini-3.5-flash`, with automatic fallback to `gemini-3.1-flash-lite`).
3. Optionally analyse new recordings automatically (`ai_autogenerate`), adjust the safety threshold
   (`aisafetythreshold`) and decide whether AI content needs a teacher review before students see
   it (`requireaireview`, on by default; it also holds back the "Notes by Gemini" of Google Meet).
4. Set the teaching context (`aicontext`): a short description of the kind of classes on the site
   (subject area, audience, exam or qualification) added to every Gemini prompt so summaries,
   topics, chapters and questions use the right focus. Default `Online training classes`; leave it
   empty to send no context. The output language follows the recording (analysis) or the requested
   course language (questions, chapters).

What is sent to the Gemini API (Google's terms for the key's project apply; check whether your
tier allows Google to use the data):

- the recording transcript (Drive transcript, auto-generated subtitles or text pasted by the
  teacher), the recording title and duration, and the teaching context;
- as a last resort, when no transcript or subtitles exist and a teacher asks for it, the recording
  video, downloaded from Drive and uploaded to the Gemini File API (the uploaded file is deleted
  after the analysis);
- for practice questions, the transcript again.

Practice questions are created in the course question bank as drafts; teachers review and publish
them, and students practise one question at a time with feedback (formative, no grade).

**yt-dlp (optional).** When available, yt-dlp fetches Google Drive's auto-generated subtitles (a
few hundred KB) instead of downloading the whole video. Install it to a persistent location that
only administrators can write (never `/tmp`), and set `ytdlppath` or put it in the PATH of the web
and cron user:

```bash
curl -sL https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp -o /usr/local/bin/yt-dlp
chmod +x /usr/local/bin/yt-dlp
```

`subtitlelanguage` (default `es`) selects the subtitle track.

### Scheduled tasks

| Task | Default schedule | Purpose |
|---|---|---|
| `\mod_googlemeet\task\notify_event` | every 5 min | Session reminders |
| `\mod_googlemeet\task\process_ai_analysis` | every 10 min | Queued AI analyses, stuck-analysis cleanup |
| `\mod_googlemeet\task\process_autosync` | every 15 min | Automatic recording sync after each session |
| `\mod_googlemeet\task\check_stale_recurrence` | Mondays 04:00 | Alert administrators about recurrences with no recordings |
| `\mod_googlemeet\task\purge_trash` | daily 03:xx | Purge recordings a teacher trashed, after `trashretentiondays` |
| `\mod_googlemeet\task\fetch_attendance` | every 30 min | Read attendance (does nothing while attendance is off) |
| `\mod_googlemeet\task\forget_attendance_passes` | daily 04:xx | Empty each entry and exit of the attendance after `attendancepassdays` |

Adhoc tasks: background Drive sync, recording enrichment (notes and transcripts), video analysis,
question generation, new-recording notifications, Calendar update and delete.

### Command-line tools

Run from the Moodle root; `--help` on each lists its options.

- `cli/process_transcripts.php`: fetch subtitles and analyse recordings in bulk.
- `cli/backfill_chapters.php`: generate timestamped chapters for recordings that already have an
  analysis.
- `cli/backfill_questions.php`: generate draft practice questions for recordings that already have
  an analysis.
- `cli/cleanup_orphans.php`: find (and, when asked, delete) data whose recording or activity no
  longer exists; a dry run by default.
- `cli/probe_recording_sources.php`: for the last sessions of one activity, print what the Google
  Calendar event, the Google Meet meeting record and the Drive search by name each return, beside the
  recordings stored. Read-only; use it when a recording does not appear.
- `cli/probe_meeting_rules.php`: print the settings Google Meet returns for the room of one activity or of
  the most recent ones (automatic recording, transcription and notes, who can enter, moderation).
  Read-only, and its output names no room and no account.

### Optional integrations

The plugin works without these; they are detected at run time.

- **Question publish check**: if a local plugin provides `local/questions/fugaslib.php` with the
  functions `fugas_campos_pregunta()` and `fugas_exigir_limpia()`, practice questions are validated
  by it before they are published. Without it the check is skipped (a debugging notice is shown).
- **E-mail wrapper**: if a class `\local_achievements\email_template` exists, the new-recording
  e-mail body is wrapped with its `wrap()` method; otherwise the plugin's own template is used.

### Moodle app

The activity, its recordings, AI content, materials and practice work in the Moodle app.


Capabilities
------------

- `mod/googlemeet:view` (manager, editing teacher, teacher, student, guest): view the activity,
  its sessions and recordings, and enter the room. Guests write nothing (no progress, practice
  answers or room-entry log).
- `mod/googlemeet:addinstance` (editing teacher, manager; cloned from
  `moodle/course:manageactivities`): add a Google Meet activity to a course.
- `mod/googlemeet:syncgoogledrive` (editing teacher, manager): sync the recordings with Google
  Drive; the manual sync and linking a recording from Drive also need `mod/googlemeet:editrecording` and the
  organiser's Google account.
- `mod/googlemeet:holdroom` (teacher, editing teacher, manager; `RISK_PERSONAL`): in the activity of a group the user is
  in, create its room, sync its recordings and set its meeting rules. It gives nothing in other activities. The
  organiser reads the addresses of the people invited in their own Google Calendar.
- `mod/googlemeet:editrecording` (editing teacher, manager; `RISK_XSS`): rename, show and hide
  recordings, move them to and from the other videos of the meeting and the trash, manage materials, view transcripts and notes,
  edit and publish AI content.
- `mod/googlemeet:removerecording` (editing teacher, manager; `RISK_DATALOSS`): move all the
  recordings of an activity to the trash at once, purge recordings for good and unlink one linked by hand
  (these two also need `mod/googlemeet:editrecording`).
- `mod/googlemeet:generateai` (editing teacher, manager; `RISK_PERSONAL`): run AI analyses and
  question generation, which send transcripts (and, as a fallback, the video) to Google Gemini.
- `mod/googlemeet:managequestions` (editing teacher, teacher, manager; `RISK_SPAM`): review, edit,
  publish and discard practice questions; queueing a generation also needs
  `mod/googlemeet:generateai`.
- `mod/googlemeet:subscriberecordings` (student, teacher, editing teacher, manager): subscribe to
  "new recording available" notifications.
- `mod/googlemeet:viewreports` (teacher, editing teacher, manager; `RISK_PERSONAL`): view and
  download the participation of the students and the attendance of each session. Whoever holds it by a role in the course also
  needs an active enrolment.
- `mod/googlemeet:manageattendance` (editing teacher, manager; `RISK_PERSONAL`): link and unlink
  Meet participants to Moodle users, move one to another student (also through a session's "Pair
  participants" view) and refetch a session's attendance.
- `mod/googlemeet:viewstaffattendance` (editing teacher, manager; `RISK_PERSONAL`): see the absent
  staff of each session and the "Staff" tab of the participation. Staff are the enrolled
  users holding `mod/googlemeet:viewreports` or core's `moodle/grade:edit`; the ones who attended a
  session are shown to every viewer of its attendance.


Settings
--------

*Site administration > Plugins > Activity modules > Google Meet*. Every setting is stored in
`config_plugins` under the module name (`googlemeet/<name>`), the convention of core's own
activity modules.

- Google: `issuerid` (the OAuth 2 service; nothing works without it), `makerecordingspublic`
  (share the recordings students can see by link, default on).
- Reminders: `notify`, `minutesbefore`, `notifyhoursbefore` (where new activities start) and
  `emailcontent` (the text of the reminder).
- Recording sync: `recordingsources` (Google Meet meeting record, Drive search by name; both on),
  `sessionwindowbefore` and `sessionwindowafter` (minutes around a session, 60 and 180),
  `extraminutes` (shortest class recording, 2), `autosynchours_default` (4 hours),
  `maxsyncattempts` (3), `syncretryinterval` (10800 seconds), `trashretentiondays` (30).
- Meeting rules: `meetingrules` (default off).
- Who can join: `meetingaccess` (default off), `meetingguestlimit` (guests per meeting, default 200).
- Abandoned series: `stalerecurrence_enabled` (default on), `stalerecurrence_weeks` (3),
  `stalerecurrence_renotifydays` (28).
- AI (Gemini): `enableai` (default off), `geminiapikey`, `aimodel`, `aicontext`,
  `ai_autogenerate`, `requireaireview` (default on), `aisafetythreshold`, `aistuckminutes`,
  `subtitlelanguage`, `ytdlppath`.
- Attendance: `attendanceenabled` (default off), `attendancepassdays` (days each entry and exit is kept, default 180, 0 = always).

The sync status page (*Site administration > Plugins > Activity modules > Google Meet sync
status*, `moodle/site:config`) lists failed automatic syncs, stuck AI analyses, failed Calendar
updates and the last sync runs.


External services
-----------------

The plugin works only with Google's services; it sends nothing anywhere else.

| Service | Credentials (configured by the administrator) | What is sent | Without it |
|---|---|---|---|
| Google Calendar API | The core OAuth 2 Google service selected in `issuerid`; each teacher links a Google account | The activity name, the session dates, times, time zone and recurrence, as the organiser's Calendar event with its Meet room. With `meetingaccess` on, also the e-mail address of each person invited to the meeting | No room can be created or updated |
| Google Drive API | Same OAuth 2 service, `drive` scope | Queries for the recordings, transcripts and "Notes by Gemini" in the organiser's Drive, and the name or link the organiser types to find a video of theirs; with `makerecordingspublic`, a link-sharing permission on each recording students can see, and its removal | No recording, transcript or notes are synced |
| Google Meet REST API | Same OAuth 2 service, `meetings.space.readonly` scope, with `recordingsources` including the meeting record (default) or `attendanceenabled` | The meeting code and the time span of the sessions, to read the meeting records of the organiser: recordings, transcripts, notes and, with attendance on, participants. With `meetingrules` on, also the `meetings.space.settings` scope and the settings chosen for the room | Recordings are found by file name only; no attendance report |
| Google Gemini API | The API key in `geminiapikey`, only with `enableai` | The transcript, title and duration of a recording and the teaching context (`aicontext`); as a last resort the recording video | No AI summary, chapters or practice questions |

Google's own terms and data handling apply to every request (see [AI features](#ai-features-google-gemini-optional)
for the Gemini tier caveat).


Data stored
-----------

The plugin owns 17 tables. A backup of the activity carries the content tables and, when user data
is included, the per-user ones; the operational logs (`googlemeet_notify_done`,
`googlemeet_sync_log`, `googlemeet_attendance_sync`) stay out of backups. Deleting the activity
deletes its rows in every table, its files and its recording preferences. `googlemeet_account` belongs to
people and not to activities: no backup, course reset or deleted activity touches it.

| Table | What it keeps | Kept until |
|---|---|---|
| `googlemeet` | The activity: schedule and its timezone, room URL, sync options and the name the search uses, the organiser's Google e-mail (`creatoremail`) and Moodle user (`creatoruserid`), and since when, the group it is for (`groupid`), the random key it shares with the activities of the other groups (`groupset`) and whether the teachers who see all groups are invited | The activity is deleted |
| `googlemeet_events` | One row per session date, with its sync attempts and whether the missing-recording alert was sent | The schedule changes or the activity is deleted |
| `googlemeet_holidays` | Exclusion periods of a recurring schedule | The teacher removes them or the activity is deleted |
| `googlemeet_cancelled` | Cancelled session dates and their reason | The teacher restores the date or the activity is deleted |
| `googlemeet_rules` | Meeting rules of the room (automatic recording, transcription, notes, who joins without asking): the choice, what the room had before, what was written and whether Google took it. No user ids | "Do not change" is chosen and the room is back as it was, or the activity is deleted |
| `googlemeet_guestlists` | One list of guests per Google Calendar event: its organiser, how many were invited and left out, the last sync and why the room is not closed | The guests are out of the event, also after the activity is deleted. After 180 days without access to the organiser's account it is given up, and the sync status says so |
| `googlemeet_guests` | Who the plugin invited to an event: the user, a keyed hash of the address (never the address) and when | A read of the event shows the address gone. An erased person leaves the hash alone, so that they are not invited again |
| `googlemeet_recordings` | Synced recordings: Drive ids and links, name, duration, the session and the recorded times, how it was found, visibility, class or other video, trash state, when the plugin shared the file, transcript, Gemini notes and whether a teacher released them | Emptied when it is deleted for good or after `trashretentiondays` in the trash: only a bare row with the Drive id stays, so that the sync does not import the file again. The activity is deleted |
| `googlemeet_ai_analysis` | Gemini output per recording (summary, key points, topics, chapters, the transcript sent) and the teacher who published it (`reviewedby`) | The recording is purged |
| `googlemeet_notify_done` | Which reminder was sent to which user for which session | The session starts, is rescheduled or is deleted; a course reset, or a privacy deletion |
| `googlemeet_recording_subs` | Users subscribed to "new recording" notifications | The user unsubscribes, a course reset, or a privacy deletion |
| `googlemeet_recording_progress` | Per user and recording: seconds viewed, "Mark as viewed", last view time | The recording is purged, a course reset, or a privacy deletion |
| `googlemeet_practice_attempts` | Per user: each practice answer and whether it was right | The recording is purged, a course reset, or a privacy deletion |
| `googlemeet_sync_log` | Operational log of Drive and Calendar syncs and of question generations, e-mail addresses masked, no user ids | 60 days (purged when a new run is logged) |
| `googlemeet_attendance` | Meet participants of a session: the matched Moodle user, display name, Google id, e-mail, first join and last leave, each entry and exit (`spans`), and whether the user ran the class when it was read (`isstaff`) | A refetch of the session, a course reset, or a privacy deletion; `spans` is emptied after `attendancepassdays` days (180) |
| `googlemeet_attendance_sync` | Per-session state of the attendance fetch (counts, last error) | The session or the activity is deleted |
| `googlemeet_account` | The Google accounts of each person: the id at Google, the address, whether they connected it or logged in with it, the service and login it came from, and when | The person, or whoever may edit accounts, removes it; the person is deleted; or a privacy deletion. Of a removed account they also logged in with, a keyed hash of the id stays, so that the next login does not store it again |

User preferences: `mod_googlemeet_lastjump_<recordingid>` (last jump point),
`mod_googlemeet_kp_<recordingid>` (key-points checklist), `mod_googlemeet_recordings_view` (cards
or list), `mod_googlemeet_participation_columns` (the columns chosen for each table of the participation),
`mod_googlemeet_meetscope` and
`mod_googlemeet_settingsscope` (when the user linked Google with the Meet scopes).

### Data requests

The privacy provider (metadata, request, userlist and user preference providers) declares and
handles:

- **Per-user tables**, exported and deleted per user: the sent-reminder log
  (`googlemeet_notify_done`), recording notification subscriptions (`googlemeet_recording_subs`),
  viewing progress (`googlemeet_recording_progress`, including "Mark as viewed"), practice answers
  (`googlemeet_practice_attempts`) and attendance read from Google Meet (`googlemeet_attendance`,
  with participants that match no Moodle user).
- **Guests of the meetings** (`googlemeet_guests`), exported per user and erased here and in the organiser's
  Google Calendar: the address goes out of the event at the next sync, which is tried again every day while the
  organiser's account cannot be used.
- **Google accounts of a person** (`googlemeet_account`), exported and deleted in the context of the user, the marks of
  removed accounts included.
- **User preferences**: the last jump point and the key-points checklist of each recording, the layout of the recordings and
  the columns of the participation.
- **Activity data that names a user**: the organiser's e-mail and Moodle user
  (`googlemeet.creatoremail`, `creatoruserid`) and the teacher who published an AI analysis
  (`googlemeet_ai_analysis.reviewedby`).
- **Content that may contain participants' names or voices** but is keyed to a recording, not a
  user: recording transcripts and Gemini notes (`googlemeet_recordings`), AI analyses, and the
  sync log, which stores e-mail addresses masked. A context-wide deletion removes them with the
  activity.
- **External locations**: Google Drive and Google Calendar (requests on behalf of the linked
  teacher account), the Google Meet REST API (recordings and attendance) and the Google Gemini API (transcripts
  and, as a fallback, the video). OAuth tokens belong to the `core_oauth2` subsystem.

A data export carries, per activity, the user's reminders, subscription, viewing progress,
practice answers, attendance and the AI analyses they published, plus the preferences above. A
deletion for a user removes those rows and the recording preferences, and clears the user as
the reviewer of an analysis (the analysis stays); a context-wide deletion also removes the attendance rows of
participants who match no Moodle user.

Recordings shared "anyone with the link" are reachable outside Moodle. The plugin takes back only the
sharing it gave: files shared before this version stay shared, and turning the setting off revokes
nothing. A recording deleted for good leaves an emptied row with its Drive id and dates, so that the
next sync does not import the file again.

A person whose attendance is erased leaves an empty row with a one-way hash of the Google account, so
that reading the class again does not store them again. Practice answers, viewing progress and
attendance are personal data; set the site's data retention policy accordingly.


Troubleshooting
---------------

- **Teachers cannot link a Google account or create a room**: a step of [Google Cloud setup](#google-cloud-setup) is
  missing. Its error table names the usual ones.
- **Nothing happens after a sync request, a save or an AI request**: cron does not run, or runs
  too rarely. The admin status page of the plugin shows the last sync runs and stuck analyses.
- **A recording never appears**: check that the organiser has no notice asking to link Google again,
  because without the Meet scope recordings are found by file name only. Then a renamed recording
  needs the "Recording name filter" of the activity settings. A recording started long before or after
  the session needs wider session windows. A recording a teacher trashed or deleted does not come
  back. `cli/probe_recording_sources.php` shows what each source returns.
- **A recording is hidden from students**: it is one of the "Other videos of this meeting", or it was
  found through a name that neither the organiser nor an administrator saved. Show it by hand.
- **Students cannot play a recording**: `makerecordingspublic` is off, so only accounts with
  explicit Drive access can play it, or the Google Workspace domain forbids sharing outside it.
- **Students do not see the AI summary, the chapters or the Gemini notes**: with `requireaireview`
  on, they stay hidden until a teacher publishes or releases them from the recording page.
- **The attendance is empty**: the organiser must unlink and link the Google account again
  if it was linked before the Meet scope was requested, the account type must expose
  conference records (consumer Gmail accounts may not), and Google keeps them for about 30 days.
  Matching participants to Moodle users by name is heuristic; people can connect their Google account, and teachers can link
  them by hand.
- **A person cannot connect their Google account**: with the audience **Internal**, Google refuses accounts of outside the
  organisation, and before the app is published it may refuse whoever is not a test user. "Already connected to another person"
  means what it says: the event "Connection of another person's Google account refused" in the site's log names the other person,
  and whoever may edit accounts removes it from their profile. An account shown there as "Linked in the login of the site" is
  known by `auth_loginsteps`, and is unlinked in that plugin.
- **Viewing progress looks approximate**: the embedded Drive player does not expose the playback
  position, so progress counts the time the page is visible, and "Continue at mm:ss" is the last
  point the user jumped to. Chapter jumps use Drive's undocumented `?t=` preview parameter.

Security problems: please do not open public issues; report them privately through
[GitHub Security Advisories](https://github.com/uaiblaine/moodle-mod_googlemeet/security/advisories/new).


Translations
------------

The Brazilian Portuguese (`lang/pt_br`) and Spanish (`lang/es`) translations are kept in this
repository and ship in its downloads and release zips. A package for the plugins directory,
which accepts only English strings, is built without them. This fork has no moodle.org entry and
no [AMOS](https://lang.moodle.org/) component of its own: both belong to the upstream
`mod_googlemeet`.


Credits
-------

This plugin is a fork of [hyukudan/moodle-mod_googlemeet](https://github.com/hyukudan/moodle-mod_googlemeet)
(PreparaOposiciones), itself a fork of the original
[ronefel/moodle-mod_googlemeet](https://github.com/ronefel/moodle-mod_googlemeet) by Rone Santos.
It started from upstream release 2.30.1 and is developed independently since; thanks to both
upstream authors for the plugin this work builds on. Parts of this fork were developed with the
assistance of AI coding tools.


License
-------

This plugin is licensed under the [GNU GPL v3 or later](http://www.gnu.org/copyleft/gpl.html).

Copyright: 2026 Anderson Blaine; portions 2020-2023 Rone Santos and 2026 PreparaOposiciones.

Google Meet, Google Drive, Google Calendar and Gemini are trademarks of Google LLC. This plugin is
not affiliated with or endorsed by Google.
