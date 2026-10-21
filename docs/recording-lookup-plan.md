# Recording lookup: from name search to Meet records, Calendar links and manual linking

Status: PROPOSED (2026-10-21). M0 done (results in §2.1); M1-M6 not started. Owner decisions
D1-D5 at the end.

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
| Folder | `Meu Drive / Google Meet / Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00`: one sub-folder **per conference**, named after title and start (recurring series not probed yet) |
| File names | `Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00 - Recording` (English suffix in a pt-BR account) and `Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00 - Anotações do Gemini` (localised suffix) |
| Timing | Conference ended 17:08; notes Doc created 17:11, MP4 created 17:14 |
| Today's name search | Found the MP4 (name starts with the activity name), searching the whole Drive since no "Meet Recordings" folder exists |
| Stored rows | **0**, about 11 h after the session ended: the sync had not imported a file the name search finds. Cause not established (autosync off for the activity, cron, or a failed attempt): read `googlemeet_events.autosynced/syncattempts/nextsyncattempt` and `googlemeet_sync_log` for activity 1 |

What this changes:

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

`install.xml` and `db/upgrade.php` in the same commit; step `2026042001`. Backup and restore carry
the new fields (`sessionid` remapped through the events mapping). No user-linked data: privacy is
unchanged; the link and unlink events carry the user in the log store as every event does.

### 3.5 Web services (`classes/external/`, `ajax => true`)

| Function | Does |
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
| Meet scope request | when attendance **or** the `meetapi` source is on | `scope::site_enabled()` widens; the existing relink notice covers teachers who must grant it again |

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
- **D4 Window defaults.** 60 minutes before, 180 after, site-wide. Per activity only if a real case
  needs it.
- **D5 Calendar Docs without the Meet API.** M0 showed localised titles ("Anotações do Gemini") and
  the transcript inside the notes Doc. Recommendation: kind from the Meet API when it answers,
  otherwise from the MIME type only (Google Doc = notes with transcript); never from the title.
