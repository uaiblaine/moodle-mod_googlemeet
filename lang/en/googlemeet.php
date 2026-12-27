<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Plugin strings are defined here.
 *
 * @package     mod_googlemeet
 * @category    string
 * @copyright   2020 Rone Santos <ronefel@hotmail.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['addcancelleddate'] = 'Add cancelled date';
$string['addholidayperiod'] = 'Add exclusion period';
$string['addtocalendar'] = 'Add to my calendar:';
$string['addtocalendar_google'] = 'Google Calendar (next class)';
$string['addtocalendar_ics'] = 'Download .ics (all upcoming classes)';
$string['adminstatus'] = 'Google Meet sync status';
$string['adminstatus_autosync'] = 'Autosync with failures or given up (last {$a} days)';
$string['adminstatus_autosynchours'] = 'Autosync (hours after the session)';
$string['adminstatus_calendar'] = 'Google Calendar and Google Meet changes that failed (last {$a} days)';
$string['adminstatus_col_activity'] = 'Activity';
$string['adminstatus_col_creator'] = 'Room organiser';
$string['adminstatus_col_lastsync'] = 'Last sync';
$string['adminstatus_deleted'] = 'Deleted activity';
$string['adminstatus_exhausted'] = 'Sessions given up';
$string['adminstatus_failedruns'] = 'Failed runs';
$string['adminstatus_intro'] = 'Background Google work of all Google Meet activities: automatic recording sync, AI analyses and Google Calendar updates. Failures are kept for {$a} days.';
$string['adminstatus_kind_caldelete'] = 'Delete event';
$string['adminstatus_kind_calupdate'] = 'Update event';
$string['adminstatus_lastauto'] = 'Last autosync';
$string['adminstatus_lastfailure'] = 'Last failure';
$string['adminstatus_lastmanual'] = 'Last manual sync';
$string['adminstatus_lastsyncs'] = 'Last sync per activity (oldest first)';
$string['adminstatus_link'] = 'Open the sync status page (autosync failures, stuck AI analyses, last sync per activity)';
$string['adminstatus_none'] = 'Nothing to report.';
$string['adminstatus_operation'] = 'Operation';
$string['adminstatus_recording'] = 'Recording';
$string['adminstatus_retries'] = 'Retries';
$string['adminstatus_retrying'] = 'Sessions waiting for a retry';
$string['adminstatus_since'] = 'Since';
$string['adminstatus_status_error'] = 'Error';
$string['adminstatus_status_exhausted'] = 'Given up';
$string['adminstatus_status_queued'] = 'Queued';
$string['adminstatus_status_retry'] = 'Nothing yet, will retry';
$string['adminstatus_status_running'] = 'Running';
$string['adminstatus_status_success'] = 'OK';
$string['adminstatus_stuckai'] = 'AI analyses that look stuck';
$string['adminstatus_truncated'] = 'Only the first {$a} activities are listed.';
$string['ai_analysis'] = 'AI analysis';
$string['ai_analysis_available'] = 'AI analysis available';
$string['ai_analysis_changed'] = 'The analysis of this recording changed after you opened it. Close this form and open it again to see the current version.';
$string['ai_analyze_empty_transcript'] = 'Please paste a transcript first';
$string['ai_analyze_replace_confirm'] = 'This will replace the current summary, key points and topics with the ones Gemini generates from the transcript, and they will be saved straight away. Chapters are not changed.';
$string['ai_analyze_success'] = 'Analysis completed! Review and save the results.';
$string['ai_analyze_transcript_hint'] = 'Paste the transcript from Google Meet and click "Analyze with Gemini" to auto-generate summary, key points and topics.';
$string['ai_analyze_with_gemini'] = 'Analyze with Gemini';
$string['ai_analyzing'] = 'Analyzing…';
$string['ai_autogenerate'] = 'Auto-generate analysis';
$string['ai_autogenerate_desc'] = 'Analyses each new recording as soon as it is synced, without waiting for a teacher to ask. It needs a transcript and never sends the video.

* **On**: when the site wants a summary for every class, and the limits of the Gemini key allow it.
* **Off**: when each teacher decides which recordings are worth analysing.

With "Review AI content and Gemini notes before students see them" on, students still wait for a teacher to publish it.';
$string['ai_badge_label'] = 'AI analysis';
$string['ai_busy'] = 'The analysis of this recording is being saved by another request. Try again in a few seconds.';
$string['ai_check_status'] = 'Check status';
$string['ai_copied'] = 'Copied!';
$string['ai_copy_transcript'] = 'Copy';
$string['ai_edit_cancel'] = 'Cancel';
$string['ai_edit_keypoints_placeholder'] = 'Enter key points (one per line)…';
$string['ai_edit_manual'] = 'Edit analysis';
$string['ai_edit_manual_title'] = 'Edit AI Analysis';
$string['ai_edit_save'] = 'Save';
$string['ai_edit_saved'] = 'Analysis saved successfully';
$string['ai_edit_saving'] = 'Saving…';
$string['ai_edit_summary_placeholder'] = 'Enter a summary of the class…';
$string['ai_edit_topics_placeholder'] = 'Enter topics (comma or newline separated)…';
$string['ai_edit_transcript_placeholder'] = 'Paste the transcript here…';
$string['ai_error'] = 'Error generating analysis: {$a}';
$string['ai_error_generic'] = 'Error generating analysis. Please try again later or contact your administrator.';
$string['ai_error_safety'] = 'Gemini blocked this analysis with its content-safety filters (it considered the content sensitive). Check the transcript, or lower the safety threshold in the plugin settings, and regenerate it.';
$string['ai_error_stuck'] = 'The analysis was stuck "in progress" for more than {$a} minutes and was stopped. It will be retried automatically; you can also regenerate it.';
$string['ai_error_unknown'] = 'An unknown error occurred. Please try again.';
$string['ai_generate'] = 'Generate AI Analysis';
$string['ai_generated_on'] = 'Generated';
$string['ai_generating'] = 'Generating analysis…';
$string['ai_invalid_analysis'] = 'The AI returned an analysis that could not be parsed: {$a}';
$string['ai_keypoints'] = 'Key Points';
$string['ai_keypoints_count'] = '{$a} key point';
$string['ai_keypoints_count_plural'] = '{$a} key points';
$string['ai_model'] = 'Model';
$string['ai_noanalysis'] = 'No AI analysis available yet.';
$string['ai_noanalysis_hint'] = 'Click the button above to generate an AI summary, key points, and transcript.';
$string['ai_not_configured'] = 'AI features are not configured. Please contact your administrator.';
$string['ai_notconfigured'] = 'AI analysis is not enabled for this site.';
$string['ai_process_task'] = 'Process pending AI analyses';
$string['ai_process_video_task'] = 'Process video AI analysis';
$string['ai_processing_background'] = 'Analysis in progress';
$string['ai_processing_background_hint'] = 'The recording transcript is being retrieved and analyzed (the video itself is not downloaded). This may take a few minutes. The page will automatically update when complete.';
$string['ai_queued_since'] = 'Queued since {$a}';
$string['ai_regenerate'] = 'Regenerate';
$string['ai_regenerate_replace_confirm'] = 'This will replace the current summary, key points, topics and chapters with a new analysis of the recording.';
$string['ai_replace_confirm_button'] = 'Replace';
$string['ai_replace_confirm_title'] = 'Replace the current analysis?';
$string['ai_replace_manual_warning'] = 'This analysis was edited by hand: those changes will be lost.';
$string['ai_save_empty'] = 'Nothing was saved: fill in at least one field.';
$string['ai_settings'] = 'AI features (Gemini)';
$string['ai_settings_desc'] = 'Summaries, key points, topics, chapters and practice questions made by Google Gemini from the transcript of each recording. Nothing is sent to Gemini until "Enable AI features" is on and there is a key.';
$string['ai_status_chip_failed_student'] = 'Analysis unavailable';
$string['ai_status_chip_failed_teacher'] = 'Analysis error';
$string['ai_status_chip_pending'] = 'Analysis queued';
$string['ai_status_chip_processing'] = 'Analysis in progress';
$string['ai_status_chip_stuck'] = 'Analysis stuck';
$string['ai_status_pending'] = 'Pending';
$string['ai_status_processing'] = 'Processing';
$string['ai_status_stuck'] = 'The analysis seems stuck: it has been "in progress" for more than {$a} minutes. You can retry it.';
$string['ai_status_stuck_panel'] = 'The analysis seems stuck (it has been in progress for too long). Use "Regenerate" to retry it.';
$string['ai_stuck_retry'] = 'Retry analysis';
$string['ai_subtitles_unavailable'] = 'No auto-generated subtitles were found for this recording. Click "Transcribe from video" to download the full recording and generate a transcript instead.';
$string['ai_summary'] = 'Summary';
$string['ai_texts_erased'] = 'The transcript and the notes of this recording were erased under a data deletion, so the AI cannot analyse it. You can still write the analysis by hand.';
$string['ai_topics'] = 'Topics';
$string['ai_transcribe_from_video'] = 'Transcribe from video';
$string['ai_transcribe_from_video_confirm'] = 'This will download the full video (may be several GB). Do you want to continue?';
$string['ai_transcript'] = 'Transcript';
$string['ai_transcript_loading'] = 'Loading transcript…';
$string['ai_transcript_unavailable'] = 'No transcript available for this recording.';
$string['ai_video_not_public'] = 'The video could not be downloaded for the full analysis: Google returned an error page instead of the video. The recording has to be shared with anyone who has the link, which the site setting "Share recordings with anyone who has the link" controls, or have automatic captions.';
$string['aicontext'] = 'Teaching context for AI';
$string['aicontext_desc'] = 'What kind of classes this site has: the subject, the audience, the exam being prepared. It goes with every request to Gemini, so that summaries, topics, chapters and practice questions use the right focus and terms. Up to 500 characters; empty sends no context.

**Example**: "Live preparation classes for nursing licensing exams".';
$string['aimodel'] = 'AI model';
$string['aimodel_desc'] = 'The Gemini model that analyses the recordings.

* **Gemini 3.5 Flash (Stable, default)**: a good balance of quality, speed and cost.
* **Gemini 3.1 Flash Lite (Stable, cheap/fast, fallback)**: the cheapest and fastest; also used by itself when the chosen model does not answer.
* **Gemini 3.1 Pro (Preview, most capable)**: the best analysis, slower and with lower limits. Google can change or remove a preview model.
* **Gemini 3 Flash (Preview)**: fast, in preview.
* **Gemini 2.5 Flash (Fast)**: the previous generation, fast.
* **Gemini 2.5 Pro (More capable)**: the previous generation, more capable and slower.

**When to use each one**

* Most sites: Gemini 3.5 Flash.
* Many recordings a day on a small budget: Gemini 3.1 Flash Lite.
* Long or very technical classes where the summaries fall short: Gemini 3.1 Pro.';
$string['aimodel_note_capable'] = 'More capable';
$string['aimodel_note_default'] = 'Stable, default';
$string['aimodel_note_fallback'] = 'Stable, cheap/fast, fallback';
$string['aimodel_note_fast'] = 'Fast';
$string['aimodel_note_preview'] = 'Preview';
$string['aimodel_note_previewcapable'] = 'Preview, most capable';
$string['aimodel_option'] = '{$a->name} ({$a->note})';
$string['aireview_bulk_hint'] = 'Open each lesson to review it, or publish them all at once if you have already checked them.';
$string['aireview_bulk_message'] = '{$a} AI summaries are waiting for your review: students cannot see them yet.';
$string['aireview_bulk_message_one'] = '1 AI summary is waiting for your review: students cannot see it yet.';
$string['aireview_chip'] = 'Pending review';
$string['aireview_pending_hint'] = 'Check the summary, key points, topics and chapters (for example, that no student personal data appears) and publish them. Saving a manual edit also publishes them.';
$string['aireview_pending_title'] = 'Pending review — students cannot see it yet';
$string['aireview_publish'] = 'Publish summary';
$string['aireview_publish_all'] = 'Publish all reviewable summaries';
$string['aireview_publish_all_button'] = 'Publish all';
$string['aireview_publish_all_confirm'] = '{$a} AI summaries will become visible to students. Have you reviewed them?';
$string['aireview_publish_changed'] = 'This summary changed after you opened the page (a new AI run finished). The page will reload so you can review the new text before publishing it.';
$string['aireview_publish_failed'] = 'The summary could not be published. Reload the page and try again.';
$string['aisafetythreshold'] = 'Gemini safety threshold';
$string['aisafetythreshold_desc'] = 'From what probability of harm Gemini refuses to process a transcript.

* **Block only high-probability harmful content (recommended)**: refuses only the clearest cases.
* **Block medium and high probability**: refuses more, with some mistakes.
* **Block low, medium and high probability (strictest)**: refuses on any suspicion.
* **Do not block (subject to Google policy)**: refuses only what Google always blocks.

**When to use each one**

* Law, health or security classes, whose words the stricter levels block by mistake: the recommended value, or no blocking if analyses still fail.
* Classes for children: medium and high.

A blocked analysis is shown to the teacher as an error that says why.';
$string['aisafetythreshold_high'] = 'Block only high-probability harmful content (recommended)';
$string['aisafetythreshold_low'] = 'Block low, medium and high probability (strictest)';
$string['aisafetythreshold_medium'] = 'Block medium and high probability';
$string['aisafetythreshold_none'] = 'Do not block (subject to Google policy)';
$string['aistuckminutes'] = 'Stuck analysis after (minutes)';
$string['aistuckminutes_desc'] = 'How many minutes an AI analysis can stay "in progress" before it is treated as stuck. At least 45.

* Teachers see it as stuck, with a button to try again.
* The scheduled task marks it as failed and tries it again.

**Example**: with 60, an analysis interrupted at 10:00 by a server restart shows as stuck at 11:00.';
$string['at'] = 'at';
$string['attachments'] = 'Files for students to download';
$string['attachments_help'] = 'Files that belong to the whole activity. Whoever can open the activity sees them as a download list on its page; without files the list does not appear.

**Example**: the course plan and the slide template used in every class. The material of a single class goes with its recording, in "Manage materials".';
$string['attachmentsheader'] = 'Attachments';
$string['attendance_activity'] = 'Read real attendance from Google Meet';
$string['attendance_activity_disabled'] = 'Attendance is not enabled for this activity. <a href="{$a}">Enable it in the activity settings</a>.';
$string['attendance_activity_help'] = 'After each session, reads from Google Meet who joined, when and for how long, and matches them to the people enrolled in the course.

* People are matched by their Google account when it is known: the organiser\'s, one already linked in this activity, one the person connected, or one somebody proved in the login of the site. Otherwise by the name.
* Whoever is not matched is listed apart, and you can link them by hand.
* Teachers appear in a list of their own.

**When to use it**

* Attendance in the live class matters for the course: turn it on before the first class.
* Students usually watch the recording: leave it off, and use the viewing report.

It works only for meetings organised by the account in "Organiser email", and Google keeps their data for about 30 days.';
$string['attendance_activity_relink'] = 'If the organiser linked their Google account before this site asked for access to the Google Meet meeting data, they have to link it again. A notice on the activity page tells them when.';
$string['attendance_all_sessions'] = 'All sessions';
$string['attendance_busy'] = 'Somebody else is changing the attendance of this activity. Try again in a few seconds.';
$string['attendance_col_clicked'] = 'Clicked to join';
$string['attendance_col_clicked_help'] = 'When this person first clicked to join the class in Moodle, from the log of the site.

* **With a time in "Joined"**: the person entered the meeting.
* **With no time in "Joined"**: the person tried. If the attendance was read already, Google Meet has no record of them in the meeting: they may have stopped at the preview, or entered with an account or a name that is not matched yet.
* **Empty, with a time in "Joined"**: the person probably entered without Moodle, from Google Calendar or from the link of the room.

A click is not attendance.';
$string['attendance_col_joined'] = 'Joined';
$string['attendance_col_left'] = 'Left';
$string['attendance_col_matchedby'] = 'Matched';
$string['attendance_col_meetname'] = 'Name in Meet';
$string['attendance_col_minutes'] = 'Minutes';
$string['attendance_col_minuteslate'] = 'Minutes late';
$string['attendance_col_name'] = 'Name';
$string['attendance_col_participanttype'] = 'Joined as';
$string['attendance_col_role'] = 'Role';
$string['attendance_col_sessions'] = 'Joins';
$string['attendance_col_status'] = 'Status';
$string['attendance_col_student'] = 'Student';
$string['attendance_download'] = 'Download attendance';
$string['attendance_header'] = 'Attendance';
$string['attendance_heading'] = 'Real attendance (Google Meet)';
$string['attendance_heading_desc'] = 'Who joined each live session, when and for how long, read from the Google Meet REST API after the session ends. Google returns only the meetings organised by the account linked in the activity, and usually gives names and Google ids rather than e-mail addresses: people are matched by their Google account when it is known, otherwise by name, and a teacher links the rest by hand.';
$string['attendance_intro'] = 'Who joined each live session, read from Google Meet after the session ends. Durations add up all the times each person was in the room.';
$string['attendance_kept'] = 'Google no longer has every meeting of this session. The attendance read before was kept.';
$string['attendance_kind_absent'] = 'Did not attend';
$string['attendance_kind_present'] = 'Attended';
$string['attendance_kind_unmatched'] = 'Not matched';
$string['attendance_link'] = 'Link';
$string['attendance_link_changed'] = 'Somebody else changed the match of this participant meanwhile. Check it and try again.';
$string['attendance_link_choose'] = 'Choose a student…';
$string['attendance_link_duplicate'] = 'That student already appears in this session.';
$string['attendance_link_label'] = 'Student for participant {$a}';
$string['attendance_link_taken'] = 'This Google account is already linked to {$a->student} in the session of {$a->session}. Undo that link there first.';
$string['attendance_link_taken_other'] = 'This Google account is already linked to another student of this activity.';
$string['attendance_linked'] = 'Participant linked. The same Google account will be matched automatically in later sessions.';
$string['attendance_login_needed'] = 'Log in with the Google account that organises the meetings to read their attendance.';
$string['attendance_matched'] = 'Participants already matched';
$string['attendance_matched_intro'] = 'A match by name can be wrong when two people have similar names. Move the participant to the student who really joined, or unpair them to leave them unmatched.';
$string['attendance_matchedby_account'] = 'by Google account';
$string['attendance_matchedby_email'] = 'by e-mail';
$string['attendance_matchedby_googleuser'] = 'linked in another session';
$string['attendance_matchedby_manual'] = 'linked by hand';
$string['attendance_matchedby_name'] = 'by name';
$string['attendance_matchedby_organiser'] = 'by the organiser\'s Google account';
$string['attendance_matchedby_unlinked'] = 'unlinked by a teacher';
$string['attendance_move'] = 'Move to another student';
$string['attendance_move_choose'] = 'Choose the student this participant really is.';
$string['attendance_move_effect'] = 'A participant signed in to Google is matched to the chosen student in later sessions too. An anonymous participant is moved in this session only, and later sessions leave that name for you to pair.';
$string['attendance_move_intro'] = '"{$a->participant}" is matched with {$a->student}. Choose the student who really joined with that name.';
$string['attendance_move_submit'] = 'Move';
$string['attendance_move_title'] = 'Move "{$a}" to another student';
$string['attendance_moved'] = 'Participant moved to the chosen student.';
$string['attendance_organiser'] = 'Organiser';
$string['attendance_pair'] = 'Pair participants';
$string['attendance_pair_absent'] = 'Students who did not attend';
$string['attendance_pair_back'] = 'Back to the session';
$string['attendance_pair_choose'] = 'Choose one student and one participant to pair.';
$string['attendance_pair_intro'] = 'Choose a student who did not attend and the Meet participant who is that student, then pair them. A participant signed in to Google is then matched to that student in later sessions too; an anonymous or phone participant is paired for this session only.';
$string['attendance_pair_noabsent'] = 'Every student attended this session.';
$string['attendance_pair_nounmatched'] = 'Every participant is matched to a user.';
$string['attendance_pair_others'] = 'Other students of the course';
$string['attendance_pair_submit'] = 'Pair';
$string['attendance_pair_unmatched'] = 'Participants not matched';
$string['attendance_refetch'] = 'Read attendance again';
$string['attendance_refetch_queued'] = 'Attendance will be read again in the next few minutes.';
$string['attendance_relink_account'] = 'Attendance is read with the Google account that organises the meetings, {$a->email}, and that is not the account linked now. <a href="{$a->url}">Unlink the Google account</a> and log in with {$a->email}.';
$string['attendance_relink_done'] = 'The Google account has been unlinked. Log in again to grant access to Meet attendance.';
$string['attendance_relink_notice'] = 'To read real attendance, link your Google account again so that Google grants access to Meet attendance data: <a href="{$a}">unlink the Google account</a> and then log in again.';
$string['attendance_relink_organiser'] = 'Attendance cannot be read until the organiser of the room ({$a}) links their Google account again from this activity.';
$string['attendance_session_heading'] = 'Session of {$a}';
$string['attendance_site_disabled'] = 'Real attendance is disabled for this site.';
$string['attendance_staff'] = 'Staff';
$string['attendance_status_done'] = 'Read';
$string['attendance_status_error'] = 'Error reading attendance';
$string['attendance_status_nodata'] = 'Google returned no meeting for this session';
$string['attendance_status_none'] = 'Not read';
$string['attendance_status_pending'] = 'Waiting to be read';
$string['attendance_status_scope'] = 'The organiser must link Google again';
$string['attendance_students'] = 'Students';
$string['attendance_title'] = 'Attendance';
$string['attendance_type_anonymous'] = 'Anonymous';
$string['attendance_type_phone'] = 'Phone';
$string['attendance_type_signedin'] = 'Signed in to Google';
$string['attendance_unlink'] = 'Unlink';
$string['attendance_unlink_title'] = 'Undo the match of "{$a}" with this student';
$string['attendance_unlinked'] = 'The participant is no longer matched to a student and will stay unmatched on later reads.';
$string['attendance_unpair'] = 'Unpair';
$string['attendanceenabled'] = 'Enable real attendance';
$string['attendanceenabled_desc'] = 'Adds to the settings of each activity the option to read its attendance. No attendance is read until a teacher turns it on there.

* It needs the permission meetings.space.readonly, the same one the Google Meet meeting record of "Where to look for recordings" uses. Google classes it as sensitive and may ask to verify your OAuth client.
* Teachers who linked their account before that permission was requested are asked to link it again.
* From then on the plugin keeps the Google account (its id and address) of whoever logs in to Moodle with Google, so that the attendance recognises them. Each person sees and removes theirs in their profile.

It stores the names of the people in the meeting and each of their entries and exits, people from outside the course included: tell the participants before turning it on.';
$string['attendancepassdays'] = 'Days each entry and exit is kept';
$string['attendancepassdays_desc'] = 'How many days after the attendance of a session is read the site keeps each time a person entered and left the meeting.

* **0**: always kept.
* **1 or more**: after that many days they are deleted. The first entry, the last exit and the total time stay in the attendance.

**Example**: with 180, the entries and exits of a session read on 1 March are deleted at the end of August.

They show when each person was away during a session. Google keeps a meeting for only 30 days: after that, what was deleted here cannot be read again.';
$string['autosync_authalert_action_api'] = 'Turn on the Google Calendar API, the Google Drive API and the Google Meet API in the Google Cloud console';
$string['autosync_authalert_action_token'] = 'Re-link the Google account from a Google Meet activity';
$string['autosync_authalert_body'] = 'Google Meet auto-sync is blocked.

Reason: {$a->reason}
Affected account: {$a->account}
Action required: {$a->action}';
$string['autosync_authalert_subject'] = '[googlemeet] Auto-sync blocked: {$a->reason}';
$string['autosyncfailed_body'] = 'Automatic sync could not find a recording in Google Drive for the session of {$a->date} in "{$a->name}" ({$a->course}) after {$a->attempts} attempts, and has stopped trying.

Check that the session was recorded and that the recording is in the organiser\'s Google Drive, then sync the recordings manually from the activity. If the sync does not find it, the organiser can link it there by hand:
{$a->url}';
$string['autosyncfailed_subject'] = 'No recording found for "{$a->name}" ({$a->date})';
$string['autosynchours'] = 'Auto-sync hours after session end';
$string['autosynchours_default'] = 'Auto-sync default hours';
$string['autosynchours_default_desc'] = 'Where new activities start in "Auto-sync hours after session end": how many hours after a session ends Moodle looks for its recording for the first time. Existing activities keep what they have.

* **0**: new activities have no automatic sync until a teacher turns it on.
* **1 or more**: the wait before the first attempt.

**Example**: with 4, a class that ends at 20:00 is looked up at midnight.';
$string['autosynchours_help'] = 'How many hours after a session ends Moodle looks for its recording for the first time.

* **0**: no automatic sync. Recordings arrive only when the organiser uses "Sync with Google Drive".
* **1 or more**: the wait before the first attempt. While there is no recording Moodle tries again, as many times and as far apart as the site sets, then stops and alerts the teachers once.

**When to use each one**

* Google usually has the recording ready soon after class and students are waiting for it: 1 or 2.
* Long classes, which Google takes longer to process: 4 or more.
* The activity is not recorded: 0, so nobody is alerted about a missing recording.

**Example**: a class ends at 20:00 with 4 here, and the site allows 3 attempts 3 hours apart. Moodle looks at midnight, 03:00 and 06:00.';
$string['autosyncproblem_body'] = 'Automatic sync could not look for the recording of the session of {$a->date} in "{$a->name}" ({$a->course}).

{$a->problem}

Once this is solved, sync the recordings from the activity:
{$a->url}';
$string['autosyncproblem_subject'] = 'Recordings of "{$a->name}" are not being synced';
$string['cachedef_userinfo'] = 'Linked Google account information (per session)';
$string['calendar_action_enterroom'] = 'Go to classroom';
$string['calendar_ics_activity'] = 'Activity page: {$a}';
$string['calendar_ics_join'] = 'Join the class: {$a}';
$string['calendar_ics_name'] = '{$a->name} ({$a->course})';
$string['calendareventname'] = 'Live class: {$a}';
$string['calsync_failed_body_delete'] = 'The activity "{$a->name}" was deleted in Moodle, but its Google Calendar event could not be deleted: {$a->reason}

Delete the event by hand in Google Calendar if it is no longer needed.';
$string['calsync_failed_body_update'] = 'The changes to "{$a->name}" were saved in Moodle, but its Google Calendar event could not be updated: {$a->reason}

Check the event in Google Calendar (name, date, times and repetition) or save the activity again once the problem is solved.';
$string['calsync_failed_subject_delete'] = 'Google Calendar event of "{$a->name}" not deleted';
$string['calsync_failed_subject_update'] = 'Google Calendar event of "{$a->name}" not updated';
$string['calsync_reason_nocreator'] = 'no single active Moodle user owns the Google account that created the room ({$a}), or the recorded organiser is deleted or suspended.';
$string['calsync_reason_notlinked'] = 'the account that created the room ({$a}) is not linked to Google in Moodle, or its access has expired.';
$string['calsync_reason_shared'] = 'another activity (a copy) uses the same Google event; it was left unchanged.';
$string['cancelleddate'] = 'Date';
$string['cancelleddates'] = 'Cancelled sessions';
$string['cancelleddates_help'] = 'Days on which a scheduled class will not take place. The session stays on the schedule marked "Cancelled", with the reason if you give one, and gets no reminder and no recording sync.

**Example**: the teacher is ill on 12 May: add that date with the reason "Teacher illness". For a whole period without classes, use "Exclusion periods".';
$string['cancelledreason'] = 'Reason (optional)';
$string['cancelledreason_placeholder'] = 'e.g., Teacher illness';
$string['chapter_copy_link'] = 'Copy link to this moment';
$string['chapter_copy_link_aria'] = 'Copy link to {$a}';
$string['chapter_jump_aria'] = '{$a->title}, starts at {$a->timestamp}';
$string['chapter_link_copied'] = 'Link to {$a} copied';
$string['chapter_link_copy_manual'] = 'Copy this link: {$a}';
$string['chapter_no_transcript_error'] = 'No transcript is available to generate chapters.';
$string['chapter_seek_announce'] = 'Video moved to {$a}';
$string['chapter_timestamp_copied'] = 'Timestamp copied: {$a}';
$string['chapter_timestamp_reference'] = 'Timestamp: {$a}';
$string['chapter_transcript_highlighted'] = 'Transcript moved to {$a}';
$string['chapters_hide'] = 'Hide';
$string['chapters_show'] = 'Show';
$string['chapters_student_hint'] = 'The video cannot be played here; use the timestamps as a reference while watching it in Drive.';
$string['chapters_teacher_hint'] = 'The video cannot be played here; select a chapter to highlight its timestamp in the transcript.';
$string['checkweekdays'] = 'Select the days of the week that fall within the selected date range.';
$string['classroom_kicker'] = 'Live class';
$string['classroom_lessons'] = 'Recorded classes';
$string['completiondetail:practice'] = 'Answer {$a} practice questions';
$string['completiondetail:recordings'] = 'Watch {$a} classes';
$string['completiondetail:watchpercent'] = 'Watch {$a}% of the classes';
$string['completionpractice'] = 'Answer at least this number of practice questions';
$string['completionpractice_help'] = 'The activity is completed when the student has answered at least this number of different practice questions of the classes. Right and wrong answers both count, and answering the same question again does not.

**Example**: with 10, a student who answers six questions of one class and four of another completes the activity.

It needs published practice questions: with fewer than this number, nobody can complete the activity.';
$string['completionrecordings'] = 'Watch at least this number of classes';
$string['completionrecordings_help'] = 'The activity is completed when the student has watched at least this number of recorded classes.

A class counts as watched after its page has been open and in view for 8 minutes, or for 60% of the recording when that is less. "Mark as viewed" does not count here, and neither do hidden recordings, those in the trash or "Other videos of this meeting".

**Example**: with 5, a student who has watched any five classes completes the activity, even if more are recorded later.';
$string['completionrule_range'] = 'Enter a whole number between 1 and {$a}.';
$string['completionwatchpercent'] = 'Watch at least this percentage of the visible classes';
$string['completionwatchpercent_help'] = 'The activity is completed when the student has watched at least this percentage of the recorded classes students can see.

A class counts as watched after its page has been open and in view for 8 minutes, or for 60% of the recording when that is less. "Mark as viewed" does not count here, and neither do hidden recordings, those in the trash or "Other videos of this meeting".

**Example**: with 80 and ten classes, the student has to watch eight. When an eleventh is recorded, the percentage is worked out again the next time the student makes progress.';
$string['continue_latest_cta'] = 'View class';
$string['continue_latest_label'] = 'Latest class';
$string['continue_watching_cta'] = 'Continue watching';
$string['continue_watching_empty'] = 'Your next pending class will appear here once classes are recorded.';
$string['continue_watching_empty_title'] = 'No pending classes';
$string['continue_watching_label'] = 'Continue watching';
$string['creatoremail'] = 'Organiser email';
$string['creatoremail_changedenied'] = 'Only a site administrator, or the owner of that Google account while signed in to it, can change the organiser email.';
$string['creatoremail_error'] = 'Enter a valid email address';
$string['creatoremail_help'] = 'The Google account that owns the room. Moodle reads the recordings from its Google Drive, and it is the only account that can use "Sync with Google Drive".

* You can enter your own connected Google account or your Moodle email.
* Only a site administrator can name somebody else.

**Example**: another teacher takes over the classes. They connect their own Google account, open these settings and enter its address here; from then on the sync searches their Google Drive.

Automatic sync and attendance stop working if this person leaves the site or disconnects Google.';
$string['creatoremail_notyours'] = 'The organiser email must be your own Google account or your Moodle email. Only a site administrator can name another user.';
$string['date'] = 'Date';
$string['drivesource_changedenied'] = 'Only the organiser or a site administrator can change this: it decides what is searched for in the organiser\'s Google Drive.';
$string['duration'] = 'Duration';
$string['earlierto'] = 'The session date cannot be earlier than the course start date ({$a}).';
$string['emailcontent'] = 'Reminder text';
$string['emailcontent_default'] = '<p>Hi %userfirstname%,</p>
<p>You have a live class on Google Meet in %coursename%:</p>
<p><b>%googlemeetname%</b></p>
<p>When: %eventdate% %duration% %timezone%</p>
<p>Join from the activity page: %url%</p>';
$string['emailcontent_desc'] = 'The text of the reminder students receive before each session. Moodle replaces these codes with the data of the student and the session:

* %userfirstname% and %userlastname%: the student\'s name.
* %coursename%: the course.
* %googlemeetname%: the activity.
* %eventdate%: the date of the session.
* %duration%: its start and end times.
* %timezone%: the student\'s timezone, which the date and the times follow.
* %url%: a link to the activity.
* %cmid%: the number of the activity, to build a link of your own.

If the field is empty, the plugin\'s own text is used, in each student\'s language.';
$string['enableai'] = 'Enable AI features';
$string['enableai_desc'] = 'Lets teachers with the right permission analyse recordings with Google Gemini. It needs the "Gemini API key".

* What is sent: the transcript, the title and the duration of the recording, and the "Teaching context for AI".
* The video itself is sent only when there is no transcript and a teacher uses "Transcribe from video".
* With it off nothing is sent, and what was already generated stays in the activities.

Transcripts can contain names and what people said: check the terms of your Gemini plan first, because some plans let Google use the data.';
$string['entertheroom'] = 'Join the live class';
$string['event_ai_analysis_reviewed'] = 'AI analysis published to students';
$string['event_ai_analysis_updated'] = 'AI analysis updated';
$string['event_attendance_participant_linked'] = 'Meet participant linked to a user';
$string['event_attendance_participant_unlinked'] = 'Meet participant unlinked from a user';
$string['event_countdown_started'] = 'Started';
$string['event_countdown_starts_in_prefix'] = 'Starts in';
$string['event_google_account_connected'] = 'Google account connected';
$string['event_google_account_refused'] = 'Connection of another person\'s Google account refused';
$string['event_google_account_removed'] = 'Google account removed';
$string['event_live_announcement'] = 'The live class has started.';
$string['event_no_upcoming'] = 'No live classes scheduled';
$string['event_participation_downloaded'] = 'Participation downloaded';
$string['event_questions_changed'] = 'Practice questions changed';
$string['event_recording_deleted'] = 'Recording deleted permanently';
$string['event_recording_linked'] = 'Recording linked by hand';
$string['event_recording_notes_reviewed'] = 'Meet notes released or withdrawn';
$string['event_recording_restored'] = 'Recording restored from the trash';
$string['event_recording_trashed'] = 'Recording moved to the trash';
$string['event_recording_unlinked'] = 'Recording unlinked';
$string['event_recording_updated'] = 'Recording updated';
$string['event_recordings_bulk_trashed'] = 'Recordings moved to the trash in bulk';
$string['event_started_ago'] = 'Started {$a} ago';
$string['event_starts_in'] = 'Starts in {$a}';
$string['event_status_cancelled'] = 'Cancelled';
$string['event_status_live'] = 'Live now';
$string['event_status_scheduled'] = 'Scheduled';
$string['event_status_soon'] = 'Starting soon';
$string['event_sync_requested'] = 'Google Drive sync requested';
$string['event_time_days'] = '{$a}d';
$string['event_time_hours'] = '{$a}h';
$string['event_time_minutes'] = '{$a} min';
$string['eventdate'] = 'Session date';
$string['eventdetails'] = 'Event details';
$string['eventroomcreated'] = 'Meet room created';
$string['eventroomentered'] = 'Live room entered';
$string['extraminutes'] = 'Shortest class recording (minutes)';
$string['extraminutes_desc'] = 'The shortest recording, in minutes, that counts as a class, from 0 to 60.

* A recording that lasts at least this long and overlaps the scheduled time of its session is a class recording.
* A shorter one, or one made wholly outside the scheduled time, goes to "Other videos of this meeting". Students do not see it until a teacher shows it, and it never counts as a class.
* A recording whose times Google does not give stays a class recording.

**Example**: with 2, a microphone test of 40 seconds goes to the other videos.

What a teacher moves by hand stays where they put it.';
$string['fetch_attendance_task'] = 'Read real attendance from Google Meet';
$string['from'] = 'from';
$string['geminiapikey'] = 'Gemini API key';
$string['geminiapikey_desc'] = 'The key that identifies this site to Google Gemini. Without it the AI features stay off. Create one in [Google AI Studio](https://aistudio.google.com/app/apikey); the usage limits and any cost are those of its project.';
$string['googleaccount_back'] = 'Back to {$a}';
$string['googleaccount_busy'] = 'This Google account is being changed right now. Try again in a few seconds.';
$string['googleaccount_cancelled'] = 'Nothing was connected. Connect the account you use in Google Meet, one that only you use.';
$string['googleaccount_confirm_no'] = 'No, do not connect it';
$string['googleaccount_confirm_text'] = 'In Google you chose {$a}. Connect it only if nobody else uses this account: every class somebody joins with it counts as yours.';
$string['googleaccount_confirm_title'] = 'Is this account only yours?';
$string['googleaccount_confirm_yes'] = 'Yes, connect it';
$string['googleaccount_connect'] = 'Connect a Google account';
$string['googleaccount_connect_another'] = 'Connect another Google account';
$string['googleaccount_connect_note'] = 'Google asks which account to use. Moodle keeps its e-mail address and its number at Google, and gets no access to your messages, files or calendar.';
$string['googleaccount_connected'] = 'Google account connected. The attendance recognises you by it in every activity, and looks for you in the classes already read.';
$string['googleaccount_contested'] = 'Somebody else here has this account too, so the attendance does not use it. Ask the administrator of the site.';
$string['googleaccount_contested_other'] = 'Somebody else has this account too, so the attendance does not use it.';
$string['googleaccount_expired'] = 'The time to confirm ran out, or the confirmation was already used. Connect the account again.';
$string['googleaccount_gone'] = 'This account is no longer there.';
$string['googleaccount_how_connect'] = 'Connected here on {$a}';
$string['googleaccount_how_login'] = 'Used to log in to this site with Google, on {$a}';
$string['googleaccount_how_site'] = 'Linked in the login of the site';
$string['googleaccount_how_site_other'] = 'Linked in the login of the site, and unlinked only there';
$string['googleaccount_intro'] = 'The attendance of the live classes knows people by their Google account, never by an e-mail address. Connect the account you use in Google Meet, once, and it recognises you in every activity of this site.';
$string['googleaccount_intro_other'] = 'The attendance of the live classes recognises {$a} by these Google accounts. Remove one that belongs to somebody else. Only the person can connect an account.';
$string['googleaccount_intro_other_none'] = 'The attendance of the live classes recognises {$a} by no Google account. Only the person can connect one.';
$string['googleaccount_line_another'] = 'The attendance recognises you by {$a->known}. To be recognised with {$a->invited}, connect that account too.';
$string['googleaccount_line_known'] = 'The attendance recognises you by {$a}.';
$string['googleaccount_line_login'] = 'The attendance recognises you by the Google account linked in your login.';
$string['googleaccount_line_unknown'] = 'The attendance does not know your Google account yet.';
$string['googleaccount_line_unused'] = 'The attendance is not using your Google account. The page of your accounts says why.';
$string['googleaccount_loggedinas'] = 'You are logged in as somebody else. The Google accounts of a person are seen and changed only in their own login.';
$string['googleaccount_manage'] = 'Manage your Google accounts';
$string['googleaccount_noaddress'] = 'A Google account';
$string['googleaccount_none'] = 'You have not connected a Google account.';
$string['googleaccount_notconfirmed'] = 'Google did not confirm the account, so nothing was connected. You can try again.';
$string['googleaccount_notice'] = 'The Google account {$a} was connected to you, and the attendance of the live classes recognises you by it. If it was not you, remove it on the page below.';
$string['googleaccount_notyours'] = 'Only the person can connect a Google account.';
$string['googleaccount_remove_effect'] = 'Classes already read keep who was recognised, also after an account is removed.';
$string['googleaccount_remove_question'] = 'The attendance will no longer recognise anybody by {$a}. Classes already read keep who was recognised.';
$string['googleaccount_remove_question_here'] = 'The account {$a} goes from this list, but it is still linked in the login of the site. The attendance goes on recognising the person by it until it is unlinked there.';
$string['googleaccount_remove_title'] = 'Remove the Google account?';
$string['googleaccount_removed'] = 'Google account removed. Classes already read keep who was recognised.';
$string['googleaccount_removed_here'] = 'Removed from this list. The account is still linked in the login of the site, so the attendance goes on recognising the person by it until it is unlinked there.';
$string['googleaccount_taken'] = 'This Google account is already connected to another person here. If it is only yours, ask the administrator of the site.';
$string['googleaccount_title'] = 'Google accounts in the attendance';
$string['googleaccount_unavailable'] = 'The attendance of this site does not use Google accounts now, so none can be connected.';
$string['googleaccount_unlinked'] = 'It is no longer linked to the login of the site, so the attendance does not use it.';
$string['googleeventcreationfailed'] = 'Google did not create the Meet room. The activity was saved without it: open the activity and click "Create the room" to try again.';
$string['googlemeet:addinstance'] = 'Add a new Google Meet™ for Moodle';
$string['googlemeet:editrecording'] = 'Edit recordings';
$string['googlemeet:generateai'] = 'Generate AI analysis for recordings';
$string['googlemeet:holdroom'] = 'Create and set up the Google Meet room of their own group';
$string['googlemeet:manageattendance'] = 'Manage attendance';
$string['googlemeet:managequestions'] = 'Manage AI practice questions for recordings';
$string['googlemeet:removerecording'] = 'Remove recordings';
$string['googlemeet:subscriberecordings'] = 'Subscribe to new recording notifications';
$string['googlemeet:syncgoogledrive'] = 'Sync with Google Drive';
$string['googlemeet:view'] = 'View Google Meet™ for Moodle content';
$string['googlemeet:viewreports'] = 'View the viewing and practice report';
$string['googlemeet:viewstaffattendance'] = 'View the attendance of the course staff';
$string['group'] = 'Who this activity is for';
$string['group_changedenied'] = 'Who this activity is for was not changed. Open the settings again and check the group.';
$string['group_closed'] = 'The group of this activity is not in this course, so only people who see all groups can enter. Choose in the settings who the activity is for.';
$string['group_copy_note'] = 'This activity is a copy and uses the room of the original. If you choose another group, it is left without a room, and you create its own on the activity page.';
$string['group_everybody'] = 'Everybody in the course';
$string['group_frozen'] = 'This activity already has classes, recordings or attendance, so who it is for can no longer change. Add another activity for other people.';
$string['group_gone'] = 'Closed: its group is not in this course';
$string['group_gone_note'] = 'The group of this activity was deleted, or did not come with the restore. Only people who see all groups can enter. Whoever you choose here will see the recordings, attendance and materials the activity already has.';
$string['group_help'] = 'Who enters this activity and takes part in its classes.

* **Everybody in the course**: everyone enrolled, as far as the access restrictions let them.
* **A group**: only its members, and the teachers who see all groups. The page, the room, the recordings, the report and the attendance are closed to everybody else, the teachers of other groups included.

**When to use each one**

* The whole course meets together: "Everybody in the course".
* Each group has its own class, at its own time or with its own teacher: one activity for each group.

**Example**: a course has the groups Morning and Evening. Add the activity "Class · Morning" for the first and "Class · Evening" for the second. The teacher of the evening does not see the recordings of the morning.

After the first class, recording or attendance this no longer changes. A teacher of the group who does not edit the course can have its room: choose "Create the room later", and they create it on the activity page with their own Google account. They then sync its recordings and set its meeting rules. A room somebody else creates stays in the account of that person.';
$string['group_line'] = 'For the group {$a}';
$string['group_notyours'] = 'Choose a group of this course that you can see.';
$string['group_organiser'] = 'The meeting is in the Google account of its organiser, who is not in this group. Add them to the group first, or enter another organiser email.';
$string['group_other'] = 'This activity is only for one group of the course, and you are not in it.';
$string['group_roomshared'] = 'An activity for other people uses this Google Meet room. Each group needs a room of its own.';
$string['groupset'] = 'Groups';
$string['groupset_account'] = 'The rooms created here are in the Google account {$a}, which becomes their organiser.';
$string['groupset_add'] = 'Add activities for these groups';
$string['groupset_add_one'] = 'Add an activity for this group';
$string['groupset_add_send'] = 'Add activities';
$string['groupset_add_title'] = 'Activities for the other groups';
$string['groupset_adddenied'] = 'Only people who edit the activities of the course and see all its groups can add activities for the other groups, on a site that creates Google Meet rooms.';
$string['groupset_added'] = 'Activities added, still without a room: {$a}.';
$string['groupset_all'] = 'See the activities of all groups';
$string['groupset_all_missing'] = 'groups without an activity: {$a}';
$string['groupset_busy'] = 'Somebody is adding activities to this course now, and nothing was added. Send the table again in a moment.';
$string['groupset_change'] = 'Apply a change to the other groups';
$string['groupset_change_busy'] = 'Somebody is changing the activities of the groups of this course now, and nothing was changed. Try again in a moment.';
$string['groupset_change_cancelled'] = 'Cancelled class: {$a}';
$string['groupset_change_cancels'] = 'Is marked as cancelled: {$a}';
$string['groupset_change_choose'] = 'What "{$a}" has and the activities of other groups do not. Choose one change: before anything is saved you see what happens in each group.';
$string['groupset_change_closed'] = 'It is closed. Choose its group first, on the page "Groups".';
$string['groupset_change_col'] = 'What happens';
$string['groupset_change_count'] = 'Activities that would change: {$a}';
$string['groupset_change_days'] = '{$a->first} to {$a->last}';
$string['groupset_change_denied'] = 'Only people who edit this activity and see all the groups of the course can apply its changes to other groups.';
$string['groupset_change_elsewhere'] = 'Only in the other groups';
$string['groupset_change_enters'] = 'Enters the schedule: {$a}';
$string['groupset_change_failed'] = 'Not changed, because something went wrong: {$a}. Choose the change again and send it.';
$string['groupset_change_file'] = 'File for students: {$a}';
$string['groupset_change_filegoes'] = 'The file leaves this activity.';
$string['groupset_change_fileout'] = 'Take out the file: {$a}';
$string['groupset_change_given'] = 'Changed: {$a}.';
$string['groupset_change_google'] = 'Where an activity has its event in Google Calendar, it is updated in the background, in the account of the organiser, and nobody gets a message: tell the students yourself.';
$string['groupset_change_hadit'] = 'Nothing to change there any more: {$a}.';
$string['groupset_change_hasfile'] = 'Its own file with this name is replaced.';
$string['groupset_change_hasintro'] = 'This description is replaced: "{$a}"';
$string['groupset_change_hasperiod'] = 'It calls this period "{$a}".';
$string['groupset_change_hasuntil'] = 'It repeats until {$a} now.';
$string['groupset_change_hidden'] = 'Activities you cannot edit are not in this table.';
$string['groupset_change_intro'] = 'Description';
$string['groupset_change_kept'] = 'Classes already held, recordings and attendance stay as they are.';
$string['groupset_change_leaves'] = 'Leaves the schedule: {$a}';
$string['groupset_change_lists'] = 'Lists on the page. {$a}';
$string['groupset_change_more'] = '{$a->classes} and {$a->count} more, the last one {$a->last}';
$string['groupset_change_never'] = 'Not here: names, groups, class times, rooms, meeting rules, attendance, completion and access restrictions. Change those in each activity.';
$string['groupset_change_noclass'] = 'It has no class on this day, so there is nothing to cancel.';
$string['groupset_change_noclasses'] = 'No class enters or leaves the schedule.';
$string['groupset_change_nofile'] = 'It does not have this file.';
$string['groupset_change_nointro'] = 'It has no description.';
$string['groupset_change_note'] = 'What you change here is only for this activity. To apply it to the other groups too, save and open "Groups".';
$string['groupset_change_nothing'] = 'There is no change of this activity to apply to the other groups now.';
$string['groupset_change_now'] = 'It has now: {$a}';
$string['groupset_change_over'] = 'This change can no longer be applied to the other groups. They may have it already.';
$string['groupset_change_period'] = 'No classes: {$a}';
$string['groupset_change_periodout'] = 'Take out the exclusion period: {$a}';
$string['groupset_change_reminders'] = 'Reminders. {$a}';
$string['groupset_change_same'] = 'Nothing to change here.';
$string['groupset_change_search'] = 'Search for recordings. {$a}';
$string['groupset_change_send'] = 'Apply to the ticked groups';
$string['groupset_change_single'] = 'It has one single date, so this is not for it.';
$string['groupset_change_sitevalue'] = 'site value';
$string['groupset_change_stale'] = 'Not changed, because something else was changed after you opened the page: {$a}. Choose the change again to see how it is now.';
$string['groupset_change_ticked'] = 'A group is ticked already only where nothing of its own is replaced or taken out.';
$string['groupset_change_until'] = 'Repeat until: {$a}';
$string['groupset_change_wrong'] = 'It cannot have this. {$a}';
$string['groupset_changed'] = 'The activities of the course changed while you were writing, and nothing was added. Check the names and the dates, and send the table again.';
$string['groupset_choosegroup'] = 'Choose its group';
$string['groupset_closed_note'] = 'Some activities here are closed. If one of them is of a group below, choose the group in its settings instead of adding another activity.';
$string['groupset_col_activity'] = 'Activity';
$string['groupset_col_group'] = 'Group';
$string['groupset_col_next'] = 'Next class';
$string['groupset_col_recording'] = 'Last recording';
$string['groupset_col_room'] = 'Room';
$string['groupset_complete'] = 'Every group already has an activity here.';
$string['groupset_copied'] = 'Everything you do not see here is copied from "{$a}": the description, the files, the notices, the restrictions, the meeting rules and the holiday periods. Cancelled sessions are not copied. The new activities start without a room: the teacher of each group creates it, or you do, on the page "Groups".';
$string['groupset_copy'] = 'Still has the room of another activity';
$string['groupset_criteria_any'] = 'In "Course completion", select the activity of every group and choose "{$a}": the activity of their own group is then enough for each member of these groups. An activity that is not listed there needs its completion tracking on first.';
$string['groupset_criteria_closed'] = 'The completion of this course depends on activities that no student can enter, because their group is not in this course: {$a}.';
$string['groupset_criteria_left'] = 'Of the selected activities, the completion of this course asks for only one. These are not selected, and the people of their groups cannot meet that condition: {$a}.';
$string['groupset_criteria_locked'] = 'The conditions are locked, because somebody already met one of them, and unlocking them deletes the completion data of the course.';
$string['groupset_criteria_many'] = 'To complete this course, everybody has to complete all of these activities, and each one is for one group only: {$a}. Only somebody who is in all of these groups can complete the course.';
$string['groupset_criteria_one'] = 'To complete this course, everybody has to complete "{$a}", which is for one group only. Nobody outside that group can complete the course.';
$string['groupset_criteria_open'] = 'Open "Course completion"';
$string['groupset_criteria_remove'] = 'In "Course completion", do not select activities that are for one group.';
$string['groupset_criteria_reopen'] = 'Choose the group in the settings of the activity, or do not select it in "Course completion".';
$string['groupset_criteria_select'] = 'In "Course completion", select them too. An activity that is not listed there needs its completion tracking on first.';
$string['groupset_denied'] = 'Only people who see all the groups of the course can open this page.';
$string['groupset_elsewhere'] = 'has another activity: {$a}';
$string['groupset_failed'] = 'The activity of this group was not added, nor were the ones after it: {$a}. Add activities again for the groups that still have none.';
$string['groupset_followers'] = 'These parts of the course open when the activity before them is completed, and with the new activities that would be the one of another group: {$a}. In their access restrictions, choose the activity by its name first.';
$string['groupset_foreverybody'] = '"{$a}" is for everybody in the course and stays that way: the people of every group go on entering it.';
$string['groupset_foreverybody_choose'] = 'If it is meant for one group, <a href="{$a}">choose the group in its settings</a> first.';
$string['groupset_hidden'] = 'A group you cannot see';
$string['groupset_login'] = 'Log in to your Google account to create the rooms that are missing. That account becomes their organiser.';
$string['groupset_missing'] = 'Groups with no activity here';
$string['groupset_noclass'] = 'No class to come';
$string['groupset_none'] = 'Choose at least one group.';
$string['groupset_noroom'] = 'No room yet';
$string['groupset_notcopyable'] = 'The access restrictions of this activity use a type that is switched off on this site, so they cannot be given to the other groups. Delete that restriction in the settings of the activity, or ask the site administrator to switch the type on again.';
$string['groupset_organiser'] = 'Organiser: {$a}';
$string['groupset_ready'] = 'Ready';
$string['groupset_restricted'] = 'The access restrictions of this activity name a grouping or another group. They are copied as they are and may keep a group out. Check them in each new activity.';
$string['groupset_rules'] = 'It starts with:';
$string['groupset_samename'] = 'Another Google Meet activity of this course, or another group in this table, has this name, and a recording found by its name would belong to neither. Write another name.';
$string['groupset_skipped'] = 'Not added, because these groups already have an activity here or no longer take part in activities: {$a}.';
$string['guestallgroups'] = 'Also invite the teachers who see all groups';
$string['guestallgroups_help'] = 'Whether the teachers who see all groups are invited to the meeting of this group too.

* When it is off, only the people of the group, its teachers included, join without asking. The other teachers have to ask.
* When it is on, those teachers join without asking, and the class appears in their Google Calendar.

**Example**: a coordinator visits the class of each group now and then. Leave it off, and they ask to join on the day. Turn it on if they come to every class.';
$string['hero_campus_calendar_link'] = 'View in campus calendar';
$string['hero_full_schedule_link'] = 'View full schedule';
$string['hero_next_classes'] = 'Upcoming classes';
$string['hero_progress_title'] = 'Your progress';
$string['hero_recorded_count'] = '{$a} recorded classes';
$string['hide'] = 'Hide';
$string['holidayenddate'] = 'End date';
$string['holidayname'] = 'Name (optional)';
$string['holidayname_placeholder'] = 'e.g., Christmas holidays';
$string['holidayperiods'] = 'Exclusion periods';
$string['holidayperiods_help'] = 'Periods without classes, such as holidays: the series creates no session on those days, first and last day included. They need "Recurring sessions" to be on.

**Example**: with 21 December to 4 January, the next class is the first one after 4 January. To cancel one class and keep it on the schedule with a reason, use "Cancelled sessions".';
$string['holidaystartdate'] = 'Start date';
$string['hub_ai_generated_note'] = 'Generated with AI from the class recording. Check it against your course materials.';
$string['hub_back_to_recordings'] = 'Back to lessons';
$string['hub_chapters_heading'] = 'Chapters';
$string['hub_chapters_hint_seek'] = 'Select one to jump to that time.';
$string['hub_cta_materials_button'] = 'See the class materials';
$string['hub_cta_practice_button'] = 'Start practice';
$string['hub_cta_practice_text'] = '{$a} exam-style questions about this class.';
$string['hub_cta_practice_title'] = 'Test yourself';
$string['hub_duration_label'] = 'Duration';
$string['hub_keypoint_check_aria'] = 'Mark key point {$a} as reviewed';
$string['hub_keypoints_hint'] = 'Tick each point once you master it. Your ticks are saved in your account.';
$string['hub_keypoints_reviewed'] = '{$a->done} of {$a->total} reviewed';
$string['hub_lesson_nav_aria'] = 'Lesson navigation';
$string['hub_meta_chapters'] = '{$a} chapters';
$string['hub_next_lesson'] = 'Next class';
$string['hub_notes_origin'] = 'Notes that Google Meet took automatically during this class. They only exist for classes where “Take notes” was turned on, which is why this tab is not shown for every class.';
$string['hub_opens_new_tab'] = 'opens in a new tab';
$string['hub_player_fallback_link'] = 'Open in Google Drive';
$string['hub_player_fallback_text'] = 'Video not loading?';
$string['hub_player_help_why'] = 'Why does this happen?';
$string['hub_previous_lesson'] = 'Previous class';
$string['hub_print_summary'] = 'Print summary';
$string['hub_read_less'] = 'Show less';
$string['hub_read_more'] = 'Read more';
$string['hub_resume_chapter'] = 'Continue with chapter “{$a->title}” ({$a->time})';
$string['hub_resume_note'] = 'The last point you opened from here.';
$string['hub_resume_time'] = 'Continue at {$a}';
$string['hub_study_aside_aria'] = 'Study this class';
$string['hub_tab_drafts'] = '{$a} draft';
$string['hub_tab_materials'] = 'Materials';
$string['hub_tab_notes_meet'] = 'Meet notes';
$string['hub_tab_questions'] = 'Questions';
$string['hub_tab_summary'] = 'Summary';
$string['hub_tab_transcript'] = 'Transcript';
$string['hub_tabs_aria'] = 'Lesson content';
$string['hub_topic_link_aria'] = 'See the classes about {$a}';
$string['hub_topics_hint'] = 'Tap a topic to see every class where it comes up.';
$string['index_myprogress'] = 'My progress';
$string['index_myprogress_value'] = '{$a->watched} of {$a->total} watched ({$a->pct}%)';
$string['index_nextsession'] = 'Next session';
$string['index_nextsession_live'] = 'Live now';
$string['index_nextsession_none'] = 'No sessions scheduled';
$string['index_recordings'] = 'Recordings';
$string['invalideventenddate'] = 'This date cannot be earlier than the "Session date"';
$string['invalideventendtime'] = 'The end time must be later than the start time';
$string['invalidholidayenddate'] = 'The end date of an exclusion period cannot be earlier than its start date';
$string['invalidissuerid'] = 'The OAuth service selected in the "Google Meet™ for Moodle" settings is not a Google service';
$string['invalidstoredurl_editor'] = 'The Google Meet URL stored for this activity is invalid, so the join button is hidden. Students can still see the recordings. <a href="{$a}">Edit the activity settings</a> to fix it.';
$string['isnotcreatoremail'] = 'Only the Google account of the organiser can sync the recordings. Log in with it. Somebody who edits the activity can also change the organiser email in its settings.';
$string['issuerid'] = 'OAuth service';
$string['issuerid_desc'] = 'The Google service that Moodle uses to reach Google Calendar and Google Drive, created in "Site administration > Server > OAuth 2 services". Until one is chosen nobody can link a Google account and no room can be created.

In the Google Cloud project, turn on the Google Calendar API, the Google Drive API and the Google Meet API.

[How to set up the Google service](https://github.com/uaiblaine/moodle-mod_googlemeet#google-cloud-setup)';
$string['lastsync'] = 'Last sync:';
$string['length_dayshours'] = '{$a->days} d {$a->hours} h';
$string['length_hours'] = '{$a} h';
$string['length_hoursminutes'] = '{$a->hours} h {$a->minutes} min';
$string['lesson_has_test'] = 'Practice test';
$string['linkrecording'] = 'Link a recording from Drive';
$string['linkrecording_alreadylinked'] = 'This video is already in this activity.';
$string['linkrecording_badlink'] = 'This is not the link of a Google Drive file. Open the video in Google Drive and copy its link.';
$string['linkrecording_busy'] = 'The recordings of this activity are being synced. Try again in a few minutes.';
$string['linkrecording_done'] = 'Recording linked to the session of {$a}. Its transcript and notes are looked for in the background.';
$string['linkrecording_done_nosession'] = 'Recording linked. Its transcript and notes are looked for in the background.';
$string['linkrecording_found'] = '{$a} videos found.';
$string['linkrecording_found_one'] = '1 video found.';
$string['linkrecording_intrash'] = 'This video is in the trash of this activity: restore it there.';
$string['linkrecording_intro'] = 'Use this when the sync did not find the recording of a class. The video stays in your Google Drive and is played from there.';
$string['linkrecording_loggedinas'] = 'You are logged in as somebody else, and this would show their Google Drive. Only they can link a recording.';
$string['linkrecording_more'] = 'Only the {$a} newest videos are shown. Search by name to find an older one.';
$string['linkrecording_none'] = 'No video was saved in your Google Drive on the days of this session. Search by name, or paste the link of the video.';
$string['linkrecording_none_name'] = 'No video found in your Google Drive.';
$string['linkrecording_nosession'] = 'None of the sessions';
$string['linkrecording_notfound'] = 'The organiser\'s Google account cannot see this file, or it is in the Google Drive trash.';
$string['linkrecording_notowner'] = 'This file belongs to another Google account. Only videos the organiser owns can be linked.';
$string['linkrecording_notready'] = 'Google Drive is still processing this video. Try again later.';
$string['linkrecording_notvideo'] = 'This file is not a video.';
$string['linkrecording_outage'] = 'Google Drive did not answer. Try again in a few minutes.';
$string['linkrecording_search'] = 'Name or link of the video';
$string['linkrecording_search_info'] = 'Leave it empty to see the videos saved up to 2 days before or after the session.';
$string['linkrecording_searching'] = 'Looking in your Google Drive…';
$string['linkrecording_session'] = 'Session';
$string['linkrecording_session_none'] = '{$a} (no recording)';
$string['linkrecording_submit'] = 'Link recording';
$string['linkrecording_unknownsession'] = 'This session has not started yet, or is not in this activity any more.';
$string['linkrecording_videos'] = 'Videos in your Google Drive';
$string['linkrecording_visible'] = 'Students see the recording as soon as you link it.';
$string['linkrecording_visible_public'] = 'Students see the recording as soon as you link it, and anyone who has the link of the video can open it in Google Drive.';
$string['list_action_aipanel'] = 'View or generate AI analysis';
$string['list_action_editai'] = 'Edit AI analysis';
$string['list_action_rename'] = 'Rename';
$string['list_action_trash'] = 'Move to trash';
$string['list_actions'] = 'Actions';
$string['list_actions_aria'] = 'Actions for "{$a}"';
$string['list_teacherstats_completed'] = 'Fully viewed: {$a}';
$string['list_teacherstats_none'] = 'No student has opened it yet';
$string['list_teacherstats_opened'] = '{$a} students have opened it';
$string['list_teacherstats_opened_one'] = '{$a} student has opened it';
$string['loading'] = 'Loading';
$string['loggedinaccount'] = 'Connected Google account';
$string['logintoaccount'] = 'Log in to your Google account';
$string['logintoyourgoogleaccount'] = 'Log in to your Google account so that Moodle creates the Google Meet room for you';
$string['logout'] = 'Logout';
$string['makerecordingspublic'] = 'Share recordings with anyone who has the link';
$string['makerecordingspublic_desc'] = 'Lets students play in Moodle the videos kept in the organiser\'s Google Drive.

* **On**: a recording students can see is shared on Google Drive as "anyone with the link" when it becomes visible. When no activity shows it to students any more, the plugin takes back the sharing it gave; sharing given by somebody else is left alone.
* **Off**: nothing is shared. Only Google accounts with access to the file, normally just the organiser, can play it.

**When to use each one**

* Students have no Google account of the institution: on.
* Recordings show people who must not be seen outside the course, and the organiser gives access in Google Drive: off.

While a recording is shared, whoever gets its link can watch it without signing in to Moodle.';
$string['manage'] = 'Manage';
$string['material_saved'] = 'Materials saved';
$string['materials_empty_teacher'] = 'No materials yet; add the first one.';
$string['materials_invalidrecording'] = 'Choose a recording to manage its materials.';
$string['materials_manage'] = 'Manage materials';
$string['materials_more'] = '+{$a} more';
$string['materials_more_aria'] = 'View {$a} more materials';
$string['materials_none'] = 'No materials are available for this recording.';
$string['materials_upload'] = 'Materials';
$string['maxrecordings'] = 'Recordings per page';
$string['maxrecordings_help'] = 'How many class recordings each page of the list shows, from 1 to 20. The rest go to the following pages.

* "Other videos of this meeting" are listed apart and do not count here.
* The Moodle app has its own page size.

**Example**: 30 recordings with 12 here make three pages.';
$string['maxsyncattempts'] = 'Max sync attempts';
$string['maxsyncattempts_desc'] = 'How many times Moodle looks for the recording of one session before it stops and alerts the teachers, once. At least 1.

* An attempt counts when the search ran and found no recording of that session.
* It does not count while Google Meet is still saving the recording, nor when Google cannot be reached.

**Example**: with 3 attempts and an interval of 10800 seconds, a session looked up for the first time at midnight is tried again at 03:00 and 06:00.

After that, the organiser can still sync by hand.';
$string['maxupcomingevents'] = 'Upcoming sessions shown';
$string['maxupcomingevents_help'] = 'How many of the next sessions the activity page and the Moodle app show, from 1 to 10. The full schedule stays available on the activity page.

**Example**: with 3 and classes on Mondays and Wednesdays, students see Monday, Wednesday and the following Monday.';
$string['meetingaccess'] = 'Who can join without asking';
$string['meetingaccess_closedelsewhere'] = 'Another activity uses this Google Meet room and closed it to people who do not take part in it. The students of this activity may have to ask to join.';
$string['meetingaccess_desc'] = 'Lets the organiser of an activity close its Google Meet room to people who do not take part in it, from the activity form.

* **Checked**: the form has the choice "Who can join without asking". It starts at "Do not change", so no room is closed until somebody chooses.
* **Unchecked**: the choice does not appear. Rooms closed before open again, and the people the plugin invited leave the events.

**When to use it**

* Links of classes are shared outside the courses: check it.
* Classes are open to anybody who has the link: leave it unchecked.

Checking it sends the e-mail addresses of the people of those activities to Google, as guests of the event in the organiser\'s calendar. It asks for one more Google permission, meetings.space.settings, which Google classes as non-sensitive: organisers who linked their account before link it again. Google may not offer the closing to an organiser\'s account, as is the case of personal accounts.';
$string['meetingaccess_held'] = 'This choice is not closing the room. {$a}';
$string['meetingaccess_held_empty'] = 'The activity has no student who can be invited yet.';
$string['meetingaccess_held_ended'] = 'The last class is over. New dates in the schedule close it again.';
$string['meetingaccess_held_event'] = 'The event was deleted in Google Calendar, or it is the event of another room.';
$string['meetingaccess_held_hidden'] = 'The activity or the course is hidden from students.';
$string['meetingaccess_held_off'] = 'The site does not offer it.';
$string['meetingaccess_held_organiser'] = 'The organiser cannot run this activity any more.';
$string['meetingaccess_held_refused'] = 'Google Calendar did not accept the guests.';
$string['meetingaccess_held_restriction'] = 'The activity has a restriction that cannot be turned into a guest list: by role, by cohort, by another plugin, or one of several alternatives.';
$string['meetingaccess_held_site'] = 'The site home has no list of participants.';
$string['meetingaccess_others'] = 'Other activities that use this room: {$a}. If you close it, their students have to ask to join.';
$string['meetingaccess_state_applied'] = 'The room is closed to other people. Checked on {$a}.';
$string['meetingaccess_state_notopened'] = 'Google Meet did not open the room. It is still closed to other people.';
$string['meetingaccess_state_opening'] = 'The room is being opened to other people.';
$string['meetingaccess_state_refused'] = 'Google Meet did not close the room: the organiser\'s Google account may not offer it, as is the case of personal accounts. The people of this activity are invited, and the others join as before.';
$string['meetingaccess_state_waiting'] = 'People are being invited. The room is closed when they are in.';
$string['meetingaccess_stillclosed'] = 'The room is still closed to other people, until it can be opened. {$a}';
$string['meetingaccess_you_invited'] = 'Join with the Google account {$a}: it is the one invited to this meeting.';
$string['meetingaccess_you_link'] = 'Be invited with another Google account';
$string['meetingaccess_you_notinvited'] = 'Moodle did not invite you to this meeting, so you may have to ask to join.';
$string['meetingguestlimit'] = 'Guests per meeting';
$string['meetingguestlimit_desc'] = 'How many guests a Google Calendar event takes, the ones a person invited in Google included. Above it, teachers come first, then who is already invited, then the others in alphabetical order. The form says how many were left out: they have to ask to join.

**Example**: with 200 and a course of 230 people, 30 have to ask.

Google documents 200 guests per event. Raise it only if your organisation\'s edition takes more.';
$string['meetingguests'] = 'Meeting guests';
$string['meetingguests_count'] = 'Invited: {$a->invited}. Left out: {$a->leftout}.';
$string['meetingguests_log_failed'] = 'the guests of the room {$a} could not be changed: the Google account of the organiser could not be used.';
$string['meetingguests_log_givenup'] = 'the guests of the room {$a} are still in the organiser\'s Google Calendar. They could not be taken out for 180 days, and nothing tries again.';
$string['meetingguests_log_nopermission'] = 'the guests of the room {$a} could not be changed: the organiser has to link their Google account again.';
$string['meetingguests_log_refused'] = 'Google Calendar did not accept the guests of the room {$a}.';
$string['meetingrule_access'] = 'Who can join without asking';
$string['meetingrule_access_help'] = 'Who enters the meeting without asking.

* **Do not change**: the room stays as it is in Google Meet.
* **Only who takes part in this activity**: everybody enrolled who can open this activity is invited to the meeting, with the Google account they linked or with their Moodle e-mail. The room is closed to other people, who have to ask to join.

**When to use each one**

* The link of the class travels outside the course: "Only who takes part in this activity".
* Guest speakers or other classes come in: "Do not change", or invite them to the event in Google Calendar, where they stay.

**Example**: a course has 40 students. The class appears in the Google Calendar of the 40, with no e-mail and without one seeing the others. Somebody who got the link from a colleague asks to join and waits for you to admit them.

The room is closed only after people are invited, and the list follows the enrolments and the groups. In the activity of a group, only the group is invited. Restrictions by date, completion or grade that everybody must meet do not change it. With a restriction by role, by cohort, by another plugin or with alternatives, and while the activity is hidden, the room is not closed. Google may also not offer this to the organiser\'s account, as is the case of personal accounts.';
$string['meetingrule_access_on'] = 'Only who takes part in this activity';
$string['meetingrule_keep'] = 'Do not change';
$string['meetingrule_notes'] = 'Take notes with Gemini automatically';
$string['meetingrule_notes_help'] = 'Whether Gemini takes notes by itself in each meeting of this room, as a document in the organiser\'s Google Drive.

* **Do not change**: the room keeps what the organiser or the organisation set in Google.
* **On**: Gemini takes notes in every meeting of this room.
* **Off**: Gemini takes notes only when somebody asks for them in the meeting.

**When to use each one**

* Students should get a summary of each class in its "Notes" tab: On.
* The organiser has no Gemini licence: Do not change.
* The organisation takes notes in every meeting, and this room must not have them: Off.

It starts when the organiser or a co-host joins from a computer. Going back to "Do not change" puts back what the room had before.';
$string['meetingrule_off'] = 'Off';
$string['meetingrule_on'] = 'On';
$string['meetingrule_recording'] = 'Record automatically';
$string['meetingrule_recording_help'] = 'Whether Google Meet starts to record by itself in each meeting of this room.

* **Do not change**: the room keeps what the organiser or the organisation set in Google.
* **On**: every meeting of this room is recorded.
* **Off**: a meeting is recorded only when somebody starts the recording in it.

**When to use each one**

* Every class has to be recorded, and people forget to press the button: On.
* The organisation records every meeting, and this room must not be recorded: Off.
* You set it in Google Calendar or in Google Meet: Do not change.

It starts when the organiser or a co-host joins from a computer, not when a student does. Google refuses it when the edition or the licence of the organiser does not include recordings; the activity page says so. Going back to "Do not change" puts back what the room had before.';
$string['meetingrule_state_applied'] = 'In force in the room. Checked on {$a}.';
$string['meetingrule_state_failed'] = 'The organiser\'s Google account could not be used.';
$string['meetingrule_state_nopermission'] = 'Waiting for the organiser to link their Google account again.';
$string['meetingrule_state_refused'] = 'Google Meet did not accept it. The organiser\'s edition or licence may not include it.';
$string['meetingrule_state_waiting'] = 'Not sent to Google Meet yet.';
$string['meetingrule_transcription'] = 'Transcribe automatically';
$string['meetingrule_transcription_help'] = 'Whether Google Meet writes down by itself what is said in each meeting of this room.

* **Do not change**: the room keeps what the organiser or the organisation set in Google.
* **On**: every meeting of this room is transcribed.
* **Off**: a meeting is transcribed only when somebody starts the transcription in it.

**When to use each one**

* The recordings are analysed with AI here, which reads the transcript: On.
* The class deals with matters that must not be written down: Off.
* You set it in Google Calendar or in Google Meet: Do not change.

It starts when the organiser or a co-host joins from a computer, and everybody in the meeting sees that it is on. Going back to "Do not change" puts back what the room had before.';
$string['meetingrules'] = 'Meeting rules';
$string['meetingrules_changedenied'] = 'Only the organiser or a site administrator can change the meeting rules: they act on the organiser\'s Google account.';
$string['meetingrules_desc'] = 'Lets the organiser of an activity turn automatic recording, transcription and notes with Gemini on or off in its Google Meet room, from the activity form.

* **Selected**: the activities whose room was created here have a "Meeting rules" section in their form. Each rule starts at "Do not change", so no room changes until somebody chooses.
* **Not selected**: the section is not shown. Rooms already changed stay as they are.

**When to use it**

* Teachers forget to start the recording: select it.
* The organisation already sets this for everybody in Google Workspace: leave it off.

It needs one more Google permission, meetings.space.settings, which Google classes as non-sensitive. Organisers who linked their account before it was requested and use a rule are asked to link it again. Google decides what each edition and licence allows, and a rule it refuses is shown in the activity and in the sync status.';
$string['meetingrules_elsewhere'] = 'Another activity already sets the rules of this Google Meet room. Change them there.';
$string['meetingrules_failed'] = 'The meeting rules were not sent to Google Meet: the Google account of the organiser ({$a}) could not be used. Check that the organiser is still in this course and has that account linked.';
$string['meetingrules_log_notundone'] = 'the room {$a} could not be put back as it was before. The organiser can change it in Google Meet.';
$string['meetingrules_readonly'] = 'Only the organiser or a site administrator changes the meeting rules.';
$string['meetingrules_refused'] = 'Google Meet did not accept these meeting rules: {$a}. The organiser\'s edition or licence may not include them.';
$string['meetingrules_relink'] = 'The meeting rules of this activity need one more Google permission. <a href="{$a}">Unlink your Google account</a> and log in again to grant it.';
$string['meetingrules_relink_organiser'] = 'The meeting rules of this activity wait for the organiser ({$a}) to link their Google account again.';
$string['meetingrules_waiting_one'] = '{$a->rule}: {$a->choice}';
$string['meetscope_relink_done'] = 'The Google account has been unlinked. Log in again to grant the Google Meet permissions.';
$string['meetscope_relink_notice'] = 'Recordings are looked up by file name only, so a recording started outside the scheduled time may be missed. To find them through the Google Meet meeting records, link your Google account again: <a href="{$a}">unlink the Google account</a> and then log in again.';
$string['messageprovider:autosyncfailed'] = 'Google Meet: no recording found after automatic sync';
$string['messageprovider:googleaccount'] = 'Google account connected to you';
$string['messageprovider:notification'] = 'Google Meet class reminder';
$string['messageprovider:recordingavailable'] = 'Google Meet recording available';
$string['messageprovider:stalerecurrence'] = 'Abandoned series of classes';
$string['minutesbefore'] = 'Minutes before';
$string['minutesbefore_desc'] = 'Where new activities start: how many minutes before each session the last reminder is sent. With 0 that reminder is not sent. Each activity can change it.

**Example**: with 10, students of a 19:00 class are reminded at about 18:50.';
$string['minutesbefore_help'] = 'How many minutes before each session the last reminder is sent. With 0 this reminder is not sent.

**Example**: with 10, students of a 19:00 class are reminded at about 18:50.

It has an effect only with "Send reminders to students" selected.';
$string['mobile_chapters'] = 'Chapters';
$string['mobile_keypoints'] = 'Key points';
$string['mobile_mark_watched'] = 'Mark as watched';
$string['mobile_materials'] = 'Materials';
$string['mobile_next'] = 'Next';
$string['mobile_open_drive'] = 'Watch in Google Drive';
$string['mobile_page_of'] = 'Page {$a->page} of {$a->pages}';
$string['mobile_prev'] = 'Previous';
$string['modulename'] = 'Google Meet™ for Moodle';
$string['modulename_help'] = 'Schedules live classes in a Google Meet room and brings their recordings into the course.

* **Room**: created in the teacher\'s Google account, with the event in Google Calendar, or an address pasted by hand.
* **Classes**: one date or a weekly series, with exclusion periods and cancelled dates, reminders and a button to join.
* **Recordings**: found in the organiser\'s Google Drive after each class and listed with materials, viewing progress and, when the site uses them, an AI summary, chapters and practice questions.

**When to use it**

* The course meets live every week and students need the recordings afterwards.
* A single live session, such as a revision class before an exam.

Google Meet and the Google Meet logo are registered trademarks of Google LLC.';
$string['modulenameplural'] = 'Google Meet™ for Moodle activities';
$string['name'] = 'Name';
$string['never'] = 'Never';
$string['noeventswithperiod'] = 'With the selected days and "Repeat every", no session falls within the chosen dates. Repeat more often or extend "Repeat until".';
$string['notes_changed'] = 'These notes changed after you opened the page. The page will reload so you can read the new text before releasing it.';
$string['notes_chip'] = 'Not released';
$string['notes_pending_hint'] = 'Read the notes (for example, check that they quote no conversation and no student personal data) and release them.';
$string['notes_pending_title'] = 'Not released — students cannot see these notes yet';
$string['notes_release'] = 'Release to students';
$string['notes_released_title'] = 'Released — students can see these notes';
$string['notes_withdraw'] = 'Withdraw from students';
$string['notification'] = 'Reminders';
$string['notify'] = 'Send reminders to students';
$string['notify_desc'] = 'Whether new activities start with student reminders on. Each activity can change it, and existing activities keep what they have.';
$string['notify_help'] = 'Sends students a reminder before each session, through the channels each one chose in their notification preferences.

* It goes to students with an active enrolment who can see the activity. Teachers get none.
* Cancelled sessions have no reminder, nor does an activity or a course that is hidden.
* "Minutes before" and "Early reminder" say when it is sent.

**Example**: with 10 in "Minutes before" and 24 hours in "Early reminder", each student gets one message the day before and another 10 minutes before class.';
$string['notifyhoursbefore'] = 'Early reminder';
$string['notifyhoursbefore_desc'] = 'Where new activities start: how many hours before each session an earlier reminder is sent, besides the one of "Minutes before". Each activity can change it.

* **Off**: only the "Minutes before" reminder is sent.
* **1 to 72 hours**: how long before the session it is sent.';
$string['notifyhoursbefore_help'] = 'A second reminder, sent some hours before each session, besides the one of "Minutes before".

* **Off**: only the "Minutes before" reminder is sent.
* **1 to 72 hours**: how long before the session it is sent. It must be earlier than "Minutes before".

**When to use each one**

* Weekly classes that students have to plan for: 24 hours.
* Daily classes, where a message the day before is one too many: off.

It has an effect only with "Send reminders to students" selected.';
$string['notifyhoursbefore_off'] = 'Off';
$string['notifyhoursbefore_tooclose'] = 'The early reminder must be sent before the "Minutes before" reminder. Choose more hours, or turn it off.';
$string['notifytask'] = 'Send Google Meet class reminders';
$string['openindrive'] = 'Open in Drive';
$string['or'] = 'or';
$string['participation_answers'] = '{$a} answers';
$string['participation_answers_enough'] = '{$a} or more';
$string['participation_any_class'] = 'All classes';
$string['participation_any_group'] = 'All groups';
$string['participation_any_question'] = 'All questions';
$string['participation_any_student'] = 'All students';
$string['participation_attention_inactive'] = 'No activity in {$a} days';
$string['participation_attention_missed'] = 'Missed the last {$a} classes';
$string['participation_attention_neverlive'] = 'Never came live';
$string['participation_attention_neverrecording'] = 'Never watched a recording';
$string['participation_badge_missed'] = 'Missed the last {$a}';
$string['participation_col_answers'] = 'Answers';
$string['participation_col_attended'] = 'Classes attended';
$string['participation_col_came'] = 'Attended';
$string['participation_col_class'] = 'Class';
$string['participation_col_followed'] = 'Live or recording';
$string['participation_col_followed_help'] = 'How many of the classes each student followed, one way or the other: they were in the live class, or watched its recording.

* **Only classes whose attendance was read count.** One still waiting, or that Google could not tell, lowers nobody\'s figure.
* **Classes before the enrolment** count only for whoever watched them.
* **"In part"** is less than half of the live class, which counts, or a recording only started, which does not.

**Example:** "12 of 15" is a student who was in 9 live classes and watched the recording of 3 others.';
$string['participation_col_last'] = 'Last activity';
$string['participation_col_late'] = 'Average delay';
$string['participation_col_length'] = 'Recording length';
$string['participation_col_live'] = 'Live';
$string['participation_col_median'] = 'Median time';
$string['participation_col_practice'] = 'Practice';
$string['participation_col_recording'] = 'Recording';
$string['participation_col_recordings'] = 'Recordings';
$string['participation_col_recordings_help'] = 'Which recordings count as watched: the ones a student watched for 60% of the video or 8 minutes, whichever comes first.

* **"Mark as viewed"** is the student\'s own note and does not count.
* **Recordings hidden from students** are in no figure.

**Example:** in a recording of 1 hour, 8 minutes are enough; in one of 5 minutes, 3 minutes are.';
$string['participation_col_strip'] = 'Last {$a} classes';
$string['participation_col_student'] = 'Student';
$string['participation_col_time'] = 'Time live';
$string['participation_col_title'] = 'Title';
$string['participation_col_unmatched'] = 'Not matched';
$string['participation_col_watched'] = 'Watched the recording';
$string['participation_col_wrong'] = 'Wrong';
$string['participation_columns'] = 'Columns';
$string['participation_columns_apply'] = 'Show these columns';
$string['participation_columns_default'] = 'Default columns';
$string['participation_correct'] = '{$a}% correct';
$string['participation_count_class'] = '{$a} class';
$string['participation_count_classes'] = '{$a} classes';
$string['participation_count_people'] = '{$a} people';
$string['participation_count_person'] = '{$a} person';
$string['participation_count_question'] = '{$a} question';
$string['participation_count_questions'] = '{$a} questions';
$string['participation_count_student'] = '{$a} student';
$string['participation_count_students'] = '{$a} students';
$string['participation_days_ago'] = '{$a} days ago';
$string['participation_empty_classes'] = 'There are no past classes yet.';
$string['participation_empty_questions'] = 'No practice question has been answered yet.';
$string['participation_empty_staff'] = 'Nobody runs this activity yet.';
$string['participation_empty_students'] = 'No student takes part in this activity yet.';
$string['participation_facet_attention'] = 'Needs attention';
$string['participation_facet_followed'] = 'Classes followed';
$string['participation_facet_note'] = 'Changes the figures, not the list.';
$string['participation_facet_pending'] = 'To resolve';
$string['participation_facet_period'] = 'Classes considered';
$string['participation_facet_reading'] = 'Attendance';
$string['participation_facet_recording'] = 'Recording';
$string['participation_facet_students'] = 'Students of';
$string['participation_facet_when'] = 'Period';
$string['participation_facet_wrong'] = 'How many got it wrong';
$string['participation_filter_remove'] = 'Remove the filter';
$string['participation_followed_few'] = 'Less than half';
$string['participation_followed_half'] = 'From half to three quarters';
$string['participation_followed_most'] = 'Three quarters or more';
$string['participation_hours'] = '{$a->h} h {$a->min} min';
$string['participation_in_force'] = 'Filters in force';
$string['participation_live_for'] = 'Live, {$a->time} of {$a->length}';
$string['participation_map_note'] = 'The {$a->shown} latest classes of {$a->total}. For others, use the filter "Classes considered"; the file has all of them.';
$string['participation_minutes'] = '{$a} min';
$string['participation_never_live'] = 'Was in no live class';
$string['participation_never_practised'] = 'Never practised';
$string['participation_newest_first'] = 'The latest class comes first.';
$string['participation_no_recording'] = 'No recording';
$string['participation_not_a_session'] = 'A recording of no scheduled class';
$string['participation_nothing_counted'] = 'No class to count';
$string['participation_nothing_matches'] = 'Nothing matches';
$string['participation_nothing_matches_help'] = 'Remove a filter or the search to see more.';
$string['participation_of'] = '{$a->n} of {$a->total}';
$string['participation_of_length'] = 'of {$a}';
$string['participation_open'] = 'Open';
$string['participation_participant'] = '{$a} participant';
$string['participation_participants'] = '{$a} participants';
$string['participation_pending_few'] = 'Less than half followed it';
$string['participation_pending_unmatched'] = 'With participants not matched';
$string['participation_period_all'] = 'All';
$string['participation_period_last10'] = 'The last 10';
$string['participation_period_lastmonth'] = 'Last month';
$string['participation_period_month'] = 'This month';
$string['participation_period_weeks4'] = 'The last 4 weeks';
$string['participation_range'] = '{$a->first} to {$a->last} of {$a->total}';
$string['participation_reading_failed'] = 'Error in the reading';
$string['participation_reading_nodata'] = 'No meeting in Google';
$string['participation_recording_started'] = 'Recording started';
$string['participation_recording_unseen'] = 'Recording not watched';
$string['participation_recording_visible'] = 'Visible to students';
$string['participation_recording_watched'] = 'Watched the recording';
$string['participation_remove_filter'] = 'Remove this filter';
$string['participation_search_class'] = 'Title or date';
$string['participation_search_for'] = 'Search: {$a}';
$string['participation_search_question'] = 'Search by text';
$string['participation_search_student'] = 'Search by name';
$string['participation_see_classes'] = 'See classes';
$string['participation_state_before'] = 'Before the enrolment';
$string['participation_state_live'] = 'Live';
$string['participation_state_none'] = 'Neither';
$string['participation_state_part'] = 'In part';
$string['participation_state_recording'] = 'Recording';
$string['participation_state_unread'] = 'Attendance not read';
$string['participation_strftimeday'] = '%d %b';
$string['participation_tab_classes'] = 'Classes';
$string['participation_tab_questions'] = 'Questions';
$string['participation_tab_staff'] = 'Staff';
$string['participation_tab_students'] = 'Students';
$string['participation_tile_came'] = 'Average attendance';
$string['participation_tile_followed'] = 'of the classes whose attendance was read';
$string['participation_tile_live'] = 'of {$a} classes read';
$string['participation_tile_live_one'] = 'of {$a} class read';
$string['participation_tile_missed'] = 'Missed the last {$a}';
$string['participation_tile_recordings'] = 'of {$a} visible recordings';
$string['participation_tile_recordings_one'] = 'of {$a} visible recording';
$string['participation_tile_recordings_title'] = 'Recordings watched';
$string['participation_tile_see'] = 'See who they are';
$string['participation_tile_unmatched'] = 'Participants not matched';
$string['participation_tile_unread'] = 'Without attendance';
$string['participation_tile_unread_none'] = 'all of them were read';
$string['participation_tile_unread_some'] = 'waiting, with an error or with no meeting';
$string['participation_tile_watched'] = 'Watched each recording';
$string['participation_tile_watched_sub'] = 'of the students, on average';
$string['participation_title'] = 'Participation';
$string['participation_view'] = 'View';
$string['participation_view_map'] = 'Map of classes';
$string['participation_view_table'] = 'Table';
$string['participation_wrong'] = '{$a} wrong';
$string['participation_wrong_half'] = 'Half or more';
$string['participation_wrong_none'] = 'Nobody';
$string['participation_wrong_some'] = 'Less than half';
$string['play'] = 'Play';
$string['player_help_body'] = 'Sign in to Google or allow third-party cookies for drive.google.com. If the recording is very recent it may not be shared with you yet: try again later or open it in Drive.';
$string['pluginadministration'] = 'Google Meet™ for Moodle administration';
$string['pluginname'] = 'Google Meet™ for Moodle';
$string['practice_back_activity'] = 'Back to the classes';
$string['practice_back_landing'] = 'Back to practice';
$string['practice_back_to_summary'] = 'Back to the summary';
$string['practice_check'] = 'Check';
$string['practice_correct'] = 'Correct';
$string['practice_correct_answer'] = 'Correct answer:';
$string['practice_failed_button'] = 'Review my wrong answers ({$a})';
$string['practice_failed_none'] = 'Nothing to review: you have no questions whose last answer was wrong.';
$string['practice_failed_start'] = 'Start review';
$string['practice_failed_text'] = 'You have {$a} questions whose last answer was wrong, across all classes.';
$string['practice_failed_title'] = 'Review my wrong answers';
$string['practice_finish'] = 'Finish';
$string['practice_incorrect'] = 'Incorrect';
$string['practice_live_score'] = 'Correct: {$a}';
$string['practice_loading'] = 'Loading questions...';
$string['practice_next'] = 'Next';
$string['practice_page_title'] = 'Practice';
$string['practice_progress'] = 'Question {$a->current} of {$a->total}';
$string['practice_result_good'] = 'Good work. Review the questions you missed and try again.';
$string['practice_result_great'] = 'Excellent: you master this class. Review it again in a few days to lock it in.';
$string['practice_result_low'] = 'Go back to the summary and key points of this class, then retry the questions you missed.';
$string['practice_retry'] = 'Retry';
$string['practice_retry_all'] = 'Repeat all';
$string['practice_review_wrong'] = 'Review missed questions ({$a})';
$string['practice_right_option'] = 'Correct answer';
$string['practice_round_review'] = 'Reviewing missed questions';
$string['practice_score'] = '{$a->correct} of {$a->total} correct';
$string['practice_session_empty'] = 'There are no questions for this practice right now.';
$string['practice_session_from'] = 'From the class: {$a}';
$string['practice_session_result_great'] = 'Excellent. Come back in a few days to consolidate it.';
$string['practice_session_result_low'] = 'Go back to the classes these questions come from, then try again.';
$string['practice_title'] = 'Practice questions';
$string['practice_topic_button'] = 'Practise by topic';
$string['practice_topic_meta'] = 'Classes: {$a->recordings} · Questions: {$a->questions}';
$string['practice_topic_none'] = 'There are no topics with published questions yet.';
$string['practice_topic_session_title'] = 'Topic: {$a}';
$string['practice_topic_text'] = 'Questions from every class that covers the topic.';
$string['practice_topic_title'] = 'Practise by topic';
$string['practice_your_answer'] = 'Your answer';
$string['privacy:aireviews'] = 'Published AI summaries';
$string['privacy:attendance'] = 'Attendance';
$string['privacy:metadata:core_oauth2'] = 'The Google Meet activity makes use of the OAuth 2 subsystem to authenticate users against Google services.';
$string['privacy:metadata:google_calendar'] = 'Calendar events and the Meet room are created and read in the user\'s Google Calendar on their behalf using their OAuth 2 authorisation.';
$string['privacy:metadata:google_calendar:guest'] = 'When the organiser closes the meeting to people who do not take part in the activity, the e-mail address of each participant (their linked Google account or their Moodle e-mail) is added as a guest of the event. The organiser sees it, and the event appears in the participant\'s Google Calendar. The other participants do not see it.';
$string['privacy:metadata:google_calendar:userid'] = 'The identity of the authenticated user is sent to Google Calendar to manage their events and Meet room.';
$string['privacy:metadata:google_drive'] = 'Recordings are read from the user\'s Google Drive on their behalf using their OAuth 2 authorisation.';
$string['privacy:metadata:google_drive:linksharing'] = 'When the site shares recordings by link, Google Drive is asked to let anyone who has the link of a recording watch it, so the voices, images and names in it are open to whoever receives that link.';
$string['privacy:metadata:google_drive:query'] = 'What the organiser types to find a video of theirs and link it as a recording.';
$string['privacy:metadata:google_drive:userid'] = 'The identity of the authenticated user is sent to Google Drive to access their recordings.';
$string['privacy:metadata:google_gemini'] = 'Recording transcripts and, as a fallback, the full recording video are sent to the Google Gemini API to generate the analysis. These may contain personal data such as participants\' names and voices.';
$string['privacy:metadata:google_gemini:duration'] = 'The duration of the recording, sent with the transcript or the video.';
$string['privacy:metadata:google_gemini:title'] = 'The name of the recording, sent with the transcript or the video. It can hold the name of the class or of a person.';
$string['privacy:metadata:google_gemini:transcript'] = 'The transcript text of the recording sent for analysis.';
$string['privacy:metadata:google_gemini:video'] = 'The full recording video file, sent for analysis when no transcript is available.';
$string['privacy:metadata:googlemeet'] = 'Information about the Google Meet activity instances.';
$string['privacy:metadata:googlemeet:creatoremail'] = 'The email address of the Google account used to create the Meet room. It is stored as an activity property; the Moodle user who owns that account is recorded separately (creatoruserid).';
$string['privacy:metadata:googlemeet:creatoruserid'] = 'The Moodle user who owns the organiser Google account; background tasks act as this user.';
$string['privacy:metadata:googlemeet_account'] = 'The Google accounts people proved to be theirs, by which the attendance of Google Meet recognises them.';
$string['privacy:metadata:googlemeet_account:email'] = 'The e-mail address of the account, as Google answered it. Emptied when the account is removed.';
$string['privacy:metadata:googlemeet_account:googleid'] = 'The id of the account at Google. When an account the person also logged in with is removed, a one-way code of it stays, so that the next login does not store it again.';
$string['privacy:metadata:googlemeet_account:issuerid'] = 'The Google service of the site the account was proved through.';
$string['privacy:metadata:googlemeet_account:linkedloginid'] = 'The linked login the account was learnt from.';
$string['privacy:metadata:googlemeet_account:source'] = 'Whether the person connected the account or logged in to Moodle with it.';
$string['privacy:metadata:googlemeet_account:timecreated'] = 'When the account was stored.';
$string['privacy:metadata:googlemeet_account:timemodified'] = 'When it was last changed.';
$string['privacy:metadata:googlemeet_account:timeremoved'] = 'When it was removed.';
$string['privacy:metadata:googlemeet_account:userid'] = 'The person whose account it is.';
$string['privacy:metadata:googlemeet_ai_analysis'] = 'AI-generated analysis of recordings. The transcript may incidentally contain the names or words of the people in the session. The content belongs to a recording; the only Moodle user stored is the teacher who published it to students (reviewedby).';
$string['privacy:metadata:googlemeet_ai_analysis:chapters'] = 'AI-generated timestamped chapters extracted from the recording transcript.';
$string['privacy:metadata:googlemeet_ai_analysis:error'] = 'The error text of a failed analysis, which may quote the transcript or the AI service\'s response.';
$string['privacy:metadata:googlemeet_ai_analysis:keypoints'] = 'AI-generated key points extracted from the recording content.';
$string['privacy:metadata:googlemeet_ai_analysis:reviewedby'] = 'The teacher who published the AI content to students.';
$string['privacy:metadata:googlemeet_ai_analysis:summary'] = 'An AI-generated summary of the recording content.';
$string['privacy:metadata:googlemeet_ai_analysis:timereviewed'] = 'When the AI content was published to students.';
$string['privacy:metadata:googlemeet_ai_analysis:topics'] = 'AI-generated topics discussed in the recording content.';
$string['privacy:metadata:googlemeet_ai_analysis:transcript'] = 'A transcript of the recording, which may contain the names or voices of session participants.';
$string['privacy:metadata:googlemeet_attendance'] = 'Participants of each live session, read from Google Meet. A participant no Moodle user matched is kept with the name, e-mail and Google id Google returned until the activity is deleted, the course is reset or the activity\'s data is deleted. A person whose attendance is erased leaves an empty row with a one-way hash, so that reading the session again does not store them again.';
$string['privacy:metadata:googlemeet_attendance:displayname'] = 'The name shown in Google Meet.';
$string['privacy:metadata:googlemeet_attendance:durationseconds'] = 'Total time in the session.';
$string['privacy:metadata:googlemeet_attendance:email'] = 'The participant e-mail, when Google provides it.';
$string['privacy:metadata:googlemeet_attendance:eventid'] = 'The session attended.';
$string['privacy:metadata:googlemeet_attendance:googleuserid'] = 'The Google id of the signed-in participant.';
$string['privacy:metadata:googlemeet_attendance:isstaff'] = 'Whether the user was running the session (a teacher, for example) when its attendance was read.';
$string['privacy:metadata:googlemeet_attendance:matchedby'] = 'How the participant was matched to the user (e-mail, Google id, name, or by a teacher).';
$string['privacy:metadata:googlemeet_attendance:participanttype'] = 'Whether the participant was signed in to Google, anonymous or joined by phone.';
$string['privacy:metadata:googlemeet_attendance:sessions'] = 'How many times the participant joined.';
$string['privacy:metadata:googlemeet_attendance:spans'] = 'Each time the participant entered and left the session.';
$string['privacy:metadata:googlemeet_attendance:timecreated'] = 'When the attendance was read from Google.';
$string['privacy:metadata:googlemeet_attendance:timejoined'] = 'When the participant first joined.';
$string['privacy:metadata:googlemeet_attendance:timeleft'] = 'When the participant last left.';
$string['privacy:metadata:googlemeet_attendance:timemodified'] = 'When the attendance was last updated.';
$string['privacy:metadata:googlemeet_attendance:userid'] = 'The matched user.';
$string['privacy:metadata:googlemeet_guestlists'] = 'The organisers of the Google Calendar events the plugin keeps guests on.';
$string['privacy:metadata:googlemeet_guestlists:creatoremail'] = 'The Google account of the organiser.';
$string['privacy:metadata:googlemeet_guestlists:creatoruserid'] = 'The organiser of the event.';
$string['privacy:metadata:googlemeet_guests'] = 'The people invited to the meeting of an activity as guests of its Google Calendar event.';
$string['privacy:metadata:googlemeet_guests:addresshash'] = 'A keyed code that recognises the e-mail address that was invited. The address itself is not stored.';
$string['privacy:metadata:googlemeet_guests:timecreated'] = 'When the person was invited.';
$string['privacy:metadata:googlemeet_guests:userid'] = 'The person who was invited.';
$string['privacy:metadata:googlemeet_meetapi'] = 'The Google Meet REST API is read with the organiser account, for the recordings and, when it is on, for the attendance: the meeting code and the time window of the sessions are sent to Google. The attendance brings the names and Google ids of the participants.';
$string['privacy:metadata:googlemeet_meetapi:displayname'] = 'Participant names and Google ids returned by Google Meet.';
$string['privacy:metadata:googlemeet_notify_done'] = 'Which reminders were sent to which user. The rows of a session are deleted once it starts.';
$string['privacy:metadata:googlemeet_notify_done:eventid'] = 'The session the reminder was about';
$string['privacy:metadata:googlemeet_notify_done:kind'] = 'Which reminder was sent (minutes before or hours before the session)';
$string['privacy:metadata:googlemeet_notify_done:timesent'] = 'When the reminder was sent';
$string['privacy:metadata:googlemeet_notify_done:userid'] = 'The user who received it';
$string['privacy:metadata:googlemeet_practice_attempts'] = 'Answers given by each user in the practice questions.';
$string['privacy:metadata:googlemeet_practice_attempts:correct'] = 'Whether the answer was correct.';
$string['privacy:metadata:googlemeet_practice_attempts:googlemeetid'] = 'The activity the answer belongs to.';
$string['privacy:metadata:googlemeet_practice_attempts:questionid'] = 'The question answered.';
$string['privacy:metadata:googlemeet_practice_attempts:recordingid'] = 'The recording the question belongs to.';
$string['privacy:metadata:googlemeet_practice_attempts:timecreated'] = 'When the answer was given.';
$string['privacy:metadata:googlemeet_practice_attempts:userid'] = 'The user who answered.';
$string['privacy:metadata:googlemeet_recording_progress'] = 'Stores each user\'s viewing progress for Google Meet recordings.';
$string['privacy:metadata:googlemeet_recording_progress:completed'] = 'Whether that time reached the point where the recording counts as watched.';
$string['privacy:metadata:googlemeet_recording_progress:markedviewed'] = 'Whether the user marked the recording as viewed by hand; it never counts towards activity completion.';
$string['privacy:metadata:googlemeet_recording_progress:recordingid'] = 'The recording ID.';
$string['privacy:metadata:googlemeet_recording_progress:timecreated'] = 'The timestamp when viewing progress was first created.';
$string['privacy:metadata:googlemeet_recording_progress:timemodified'] = 'The timestamp when viewing progress was last updated.';
$string['privacy:metadata:googlemeet_recording_progress:userid'] = 'The user ID.';
$string['privacy:metadata:googlemeet_recording_progress:watchedseconds'] = 'Seconds the page of the recording was open and in view.';
$string['privacy:metadata:googlemeet_recording_subs'] = 'Stores users who have subscribed to notifications when new recordings are available for a Google Meet activity.';
$string['privacy:metadata:googlemeet_recording_subs:googlemeetid'] = 'The Google Meet activity ID.';
$string['privacy:metadata:googlemeet_recording_subs:timecreated'] = 'When the user subscribed to the notifications.';
$string['privacy:metadata:googlemeet_recording_subs:userid'] = 'The user ID.';
$string['privacy:metadata:googlemeet_recordings'] = 'Information about recordings synced from Google Drive, including the original Meet transcript and the Gemini notes. Both may contain the names or words of the people in the session. The data belongs to a recording, not to a Moodle user.';
$string['privacy:metadata:googlemeet_recordings:name'] = 'The name of the recording file.';
$string['privacy:metadata:googlemeet_recordings:notesdocid'] = 'The Google Drive document identifier of the recording notes.';
$string['privacy:metadata:googlemeet_recordings:notestext'] = 'The Gemini-generated meeting notes for the recording, which may contain the names or contributions of session participants.';
$string['privacy:metadata:googlemeet_recordings:transcriptfileid'] = 'The Google Drive file identifier of the recording transcript.';
$string['privacy:metadata:googlemeet_recordings:transcripttext'] = 'The original Google Meet transcript of the recording, which may contain the names or speech of session participants.';
$string['privacy:metadata:googlemeet_recordings:webviewlink'] = 'The Google Drive link used to view the recording.';
$string['privacy:metadata:googlemeet_sync_log'] = 'Log of the syncs with Google Drive and Google Calendar, one row per run, kept for 60 days. It stores no user id.';
$string['privacy:metadata:googlemeet_sync_log:message'] = 'The result or error text of the run; it can name the organiser\'s Google account, whose e-mail address is stored masked.';
$string['privacy:metadata:googlemeet_sync_log:timequeued'] = 'When the run was requested.';
$string['privacy:metadata:preference:keypoints'] = 'The review checklist state of the key points in each recording (one preference per recording): which key points the user marked as reviewed.';
$string['privacy:metadata:preference:lastjump'] = 'The last chapter or timestamp the user jumped to in each recording (one preference per recording), used to offer "Continue at". It is not the real playback position.';
$string['privacy:metadata:preference:meetscope'] = 'When the user linked Google with access to the Google Meet meeting data.';
$string['privacy:metadata:preference:participationcolumns'] = 'The columns you chose for each table of the participation page.';
$string['privacy:metadata:preference:recordingsview'] = 'The recordings layout the user chose on the activity page (cards or list), shared by every Google Meet activity.';
$string['privacy:metadata:preference:settingsscope'] = 'When the user linked Google with the permission to change the settings of their Google Meet rooms.';
$string['privacy:practiceattempts'] = 'Practice answers';
$string['process_autosync_task'] = 'Auto-sync Google Meet recordings after sessions end';
$string['process_recording_enrichment_task'] = 'Fetch the transcripts and notes of new Google Meet recordings';
$string['progress_count_started'] = '{$a} started';
$string['progress_count_started_one'] = '{$a} started';
$string['progress_count_watched'] = '{$a} viewed';
$string['progress_count_watched_one'] = '{$a} viewed';
$string['progress_summary_detail'] = '{$a->watched} · {$a->started} of {$a->total} classes';
$string['progress_summary_watchedonly'] = '{$a->watched} of {$a->total} classes';
$string['question_advanced_edit'] = 'Advanced edit in question bank';
$string['question_answer_correct'] = 'Correct';
$string['question_answer_option'] = 'Answer {$a}';
$string['question_bulk_actions'] = 'Actions for the selected questions';
$string['question_bulk_discard'] = 'Discard selected';
$string['question_bulk_discard_confirm'] = 'Discard the selected draft questions?';
$string['question_bulk_publish_count'] = 'Publish selected ({$a})';
$string['question_category_name'] = 'Google Meet: {$a}';
$string['question_correct_answer'] = 'Correct answer';
$string['question_deselect_all'] = 'Deselect all';
$string['question_discard'] = 'Discard';
$string['question_discard_confirm'] = 'Discard this draft question?';
$string['question_discard_ready_error'] = 'Only draft questions can be discarded.';
$string['question_edit'] = 'Edit';
$string['question_empty_student'] = 'No questions have been published for this class yet.';
$string['question_empty_teacher'] = 'Generate questions with AI to create drafts for teacher review.';
$string['question_explanation'] = 'Explanation and reference';
$string['question_generate_ai'] = 'Generate questions with AI';
$string['question_generate_failed'] = 'The last request to generate questions failed. You can try again.';
$string['question_generate_more'] = 'Generate more';
$string['question_generate_task'] = 'Generate Google Meet AI questions';
$string['question_generated'] = 'The questions have been generated.';
$string['question_generating'] = 'Generating questions...';
$string['question_no_reference'] = 'no reference detected';
$string['question_no_transcript_error'] = 'No transcript is available to generate questions.';
$string['question_practice_stats'] = 'Practice: {$a->pct}% correct ({$a->attempts} answers from {$a->users} students)';
$string['question_publish'] = 'Publish';
$string['question_publish_activity'] = 'Publish all draft questions in the activity';
$string['question_publish_activity_confirm'] = '{$a} draft questions from every class of this activity will be published and students will see them in the practice. Each class is published as a whole or not at all: if one of its questions fails the automatic check, that class stays in draft.';
$string['question_publish_activity_count'] = 'Publish all drafts in the activity ({$a})';
$string['question_publish_activity_none'] = 'There are no draft questions in this activity.';
$string['question_publish_activity_partial'] = '{$a} questions published. These classes stayed in draft:';
$string['question_publish_batch_failed'] = 'No question was published: a batch is published as a whole or not at all. Fix the question below and try again.';
$string['question_publish_error'] = 'The questions could not be published.';
$string['question_publish_recording'] = 'Publish all for this class';
$string['question_publish_recording_confirm'] = 'The {$a} draft questions of this class will be published and students will see them in the practice.';
$string['question_publish_recording_count'] = 'Publish all for this class ({$a})';
$string['question_publish_recording_failed'] = '{$a} questions not published in';
$string['question_published_count'] = '{$a} questions published.';
$string['question_publishing'] = 'Publishing…';
$string['question_reference_label'] = 'Reference:';
$string['question_reload'] = 'Refresh the page';
$string['question_select_all'] = 'Select all';
$string['question_status_draft'] = 'Draft';
$string['question_status_published'] = 'Published';
$string['question_stem'] = 'Question';
$string['question_unpublish'] = 'Unpublish';
$string['question_unpublish_confirm'] = 'Unpublish this question? Students will no longer see it.';
$string['recordedspan_times'] = 'Recorded {$a->start}–{$a->end}';
$string['recording'] = 'Recording';
$string['recording_embed_unavailable'] = 'This recording cannot be played embedded.';
$string['recording_embed_unavailable_help'] = 'It may not be shared yet or it is not a Drive video file. Try opening it in Drive.';
$string['recording_hidden'] = 'Hidden from students';
$string['recording_hide_from_students_button'] = 'Hide from students';
$string['recording_mark_viewed'] = 'Mark as viewed';
$string['recording_new'] = 'New';
$string['recording_play_aria'] = 'Open recorded class';
$string['recording_progress_aria'] = 'Viewing status: {$a}';
$string['recording_progress_completed'] = 'Viewed';
$string['recording_progress_left'] = '{$a} min left to count as viewed';
$string['recording_progress_left_one'] = '{$a} min left to count as viewed';
$string['recording_progress_meter'] = 'Viewing time that counts towards “Viewed”';
$string['recording_progress_partial'] = 'Started';
$string['recording_progress_saving'] = 'Saving...';
$string['recording_progress_unseen'] = 'Not viewed';
$string['recording_purge'] = 'Delete permanently';
$string['recording_purge_confirm'] = 'Delete this recording permanently? Its AI analysis, viewing progress, practice answers and materials will also be removed. The file stays in Google Drive, and the sync will not bring it back, here or in another activity of this course.';
$string['recording_rename'] = 'Rename recording';
$string['recording_renamed'] = 'Name saved.';
$string['recording_restore'] = 'Restore';
$string['recording_resume_note'] = 'Last point you jumped to from Moodle (not the exact playback position).';
$string['recording_show_to_students_button'] = 'Show to students';
$string['recording_shown'] = 'Visible to students';
$string['recording_trash'] = 'Delete';
$string['recording_trash_aria'] = 'Move recording to trash';
$string['recording_trash_confirm'] = 'This recording will be moved to the trash. The sync will not bring it back, here or in another activity of this course; you can restore it later.';
$string['recording_view_summary'] = 'View summary';
$string['recording_watch_cta'] = 'Open class';
$string['recordingavailable_subject_many'] = '{$a->count} new recordings available in {$a->name}';
$string['recordingavailable_subject_one'] = 'New recording available in {$a->name}';
$string['recordingextras'] = 'Other videos of this meeting';
$string['recordingextras_help'] = 'Recordings made outside the scheduled time or shorter than {$a} minutes. They are hidden from students until you show them, and they never count as classes.';
$string['recordingfilter'] = 'Recording name filter';
$string['recordingfilter_help'] = 'Extra text to look for in the file names of the organiser\'s Google Drive. The sync already finds recordings by the meeting record of the room, its code and the activity name; the filter **adds** the files whose name contains this text and never leaves any out.

**When to use it**

* The recordings have another name, for example the title of an older event in Google Calendar: type the part all of them share.
* The recordings already appear in the activity: leave it empty.

**Example**: the activity is called "Biology" and the files "Unit 3 class - 2026/10/20": type "Unit 3 class".

Choose text that only the recordings of this class have, because a common word brings other videos of the same account. Only the organiser or a site administrator can change the filter.';
$string['recordingfilter_placeholder'] = 'e.g. Unit 3 class';
$string['recordingmakeextra'] = 'Move to other videos';
$string['recordingmakemain'] = 'Show as a class recording';
$string['recordingnotfound'] = 'This recording is no longer available or has been deleted.';
$string['recordingnotice_button_many'] = 'Watch the recordings';
$string['recordingnotice_button_one'] = 'Watch the recording';
$string['recordingnotice_chapters'] = 'Chapters';
$string['recordingnotice_closing'] = 'Time to review! Going over the classes is one of the best ways to consolidate what you learned.';
$string['recordingnotice_greeting'] = 'Hi {$a},';
$string['recordingnotice_greeting_noname'] = 'Hi,';
$string['recordingnotice_intro_many'] = '{$a->count} new recordings are now available in "{$a->name}".';
$string['recordingnotice_intro_one'] = 'A new recording is now available in "{$a}".';
$string['recordingnotice_title_many'] = '{$a} new recordings available';
$string['recordingnotice_title_one'] = 'New recording available';
$string['recordingnotificationsubscription'] = 'Recording notification subscription';
$string['recordingprogress'] = 'Recording viewing progress';
$string['recordingrunspastend'] = 'Recording continued {$a} min after the scheduled end';
$string['recordings'] = 'Recordings';
$string['recordings_filter_all'] = 'All';
$string['recordings_filter_all_topics'] = 'All topics';
$string['recordings_filter_clear'] = 'Clear filters';
$string['recordings_filter_pending'] = 'Not viewed ({$a})';
$string['recordings_filters'] = 'Filters';
$string['recordings_filters_active'] = 'Active filters: {$a}';
$string['recordings_no_filter_results'] = 'No classes match the current filters.';
$string['recordings_no_query_results'] = 'No classes match "{$a}".';
$string['recordings_page_next'] = 'Next';
$string['recordings_page_previous'] = 'Previous';
$string['recordings_pagination_aria'] = 'Lessons pagination';
$string['recordings_pagination_info'] = 'Showing {$a->start} to {$a->end} of {$a->total} classes';
$string['recordings_pending_filter_aria'] = 'Filter by viewing status';
$string['recordings_pending_none'] = 'You have viewed every class. Well done!';
$string['recordings_query_results'] = 'Classes containing "{$a->query}": {$a->total} (in the title, summary, topics, notes or transcript)';
$string['recordings_query_results_student'] = 'Classes containing "{$a->query}": {$a->total} (in the title, summary or topics)';
$string['recordings_search_button'] = 'Search';
$string['recordings_search_label'] = 'Search classes';
$string['recordings_search_placeholder'] = 'Search recorded classes…';
$string['recordings_search_placeholder_student'] = 'Search recorded classes…';
$string['recordings_sort_by'] = 'Sort by';
$string['recordings_topics_overflow_aria'] = '{$a} more topics';
$string['recordings_trash_count'] = 'Trash ({$a})';
$string['recordings_trash_created_at'] = 'Recorded';
$string['recordings_trash_deleted_at'] = 'Deleted';
$string['recordings_trash_purgeon'] = 'Will be deleted on {$a}';
$string['recordings_trash_purgesoon'] = 'Will be deleted shortly';
$string['recordings_view_cards'] = 'Cards';
$string['recordings_view_label'] = 'View';
$string['recordings_view_list'] = 'List';
$string['recordingsorder'] = 'Recordings order';
$string['recordingsorder_asc'] = 'Oldest first';
$string['recordingsorder_asc_short'] = 'Oldest';
$string['recordingsorder_desc'] = 'Newest first';
$string['recordingsorder_desc_short'] = 'Recent';
$string['recordingsorder_help'] = 'The order in which the list of recordings opens. Anybody can switch it on the page for their own visit.

* **Newest first**: the last class recorded comes at the top.
* **Oldest first**: the first class of the course comes at the top.

**When to use each one**

* Students come back every week for the class they have just had: newest first.
* The recordings are a course to follow from the beginning: oldest first.';
$string['recordingsource_drivesearch'] = 'Drive search by name';
$string['recordingsource_meetapi'] = 'Google Meet meeting record';
$string['recordingsources'] = 'Where to look for recordings';
$string['recordingsources_desc'] = 'Where the sync looks for recordings. With both selected, it uses the meeting record first and adds what only the search by name finds.

* **Google Meet meeting record**: asks Google which recordings each meeting of the room had. It finds recordings with any file name and tells which session each one belongs to.
* **Drive search by name**: looks in the organiser\'s Google Drive for videos whose name contains the meeting code, the activity name or the "Recording name filter".

**When to use each one**

* Most sites: both.
* Google has not approved the Meet permission for your OAuth client: only the search by name.
* The organisers keep other videos with similar names in the same Google Drive: only the meeting record.

The meeting record needs an extra permission, meetings.space.readonly, which Google classes as sensitive. Teachers who linked their account before it was requested are asked to link it again; until then only the search by name runs for them.';
$string['recordingssettings'] = 'Recordings display settings';
$string['recordingswiththename'] = 'Name of the recordings searched:';
$string['recordingsync'] = 'Recording sync';
$string['recurrenceeventdate'] = 'Recurring sessions';
$string['recurrenceeventdate_help'] = 'Creates a series of sessions, all with the same start and end time, from the "Session date" to "Repeat until".

* **Repeat on**: the days of the week with class. The "Session date" is always the first session, even when its day is not selected.
* **Repeat every**: the number of weeks between one week with classes and the next.
* **Repeat until**: the last day that can have a session, at most one year after the first.

**When to use it**

* The class meets every week: select its days and repeat every 1 week.
* The class meets every other week: repeat every 2 weeks.
* A single class: leave the series off.

**Example**: first session on Monday 2 March, repeated on Monday and Wednesday every 1 week until 25 March, gives eight sessions.

The times keep the timezone of the activity: a teacher in another timezone can edit it without moving the sessions.';
$string['reminder_subject_hours'] = 'Upcoming live class: {$a->name} - {$a->date} {$a->start}-{$a->end} ({$a->timezone})';
$string['reminder_subject_minutes'] = 'Starting soon: {$a->name} - {$a->date} {$a->start}-{$a->end} ({$a->timezone})';
$string['removecancelleddate'] = 'Remove';
$string['removeholidayperiod'] = 'Remove';
$string['repeatasfollows'] = 'Repeat the session as follows';
$string['repeatevery'] = 'Repeat every';
$string['repeaton'] = 'Repeat on';
$string['repeatuntil'] = 'Repeat until';
$string['report_cell_marked'] = 'Marked as viewed by the student';
$string['report_download'] = 'Download the report';
$string['report_question_deleted'] = '(deleted question)';
$string['requireaireview'] = 'Review AI content and Gemini notes before students see them';
$string['requireaireview_desc'] = 'Keeps what an AI wrote hidden from students until a teacher has checked it.

* **On**: a new or regenerated AI analysis (summary, key points, topics and chapters) waits until a teacher publishes it or saves an edit of it. The "Notes by Gemini" that Google Meet wrote wait until a teacher releases them.
* **Off**: students see both as soon as they are ready.

**When to use each one**

* Notes and summaries can name the people in the class or repeat what they said: on, the recommended value.
* Classes with no students taking part, such as recorded lectures: off can be enough.

Practice questions always start as drafts, whatever is chosen here.';
$string['reset_userdata'] = 'Delete viewing progress, practice attempts, subscriptions and attendance';
$string['reset_userdata_help'] = 'Deletes what the people of the course did in every Google Meet activity:

* viewing progress, "Continue at" and the ticks in the key points;
* practice answers;
* subscriptions to new recordings and the log of reminders sent;
* the attendance read from Google Meet.

Recordings, AI summaries and practice questions stay.

**Example**: a new class starts in the same course and will use last year\'s recordings.';
$string['room_create'] = 'Create the room';
$string['room_create_account'] = 'The room and its Google Calendar event are created in the account {$a}, which becomes the organiser.';
$string['room_create_again'] = 'Try again';
$string['room_create_busy'] = 'Somebody was creating the room at the same moment. If it is not here yet, try again.';
$string['room_create_colleague'] = 'To have a colleague organise the class, ask them to open this activity and create the room.';
$string['room_create_copy'] = 'Students will join through the new room. The recordings already listed stay, and the link used until now goes on working for the other activity.';
$string['room_create_denied'] = 'Google does not let this account create the room. Ask the administrator of your Google Workspace whether the account can use Google Calendar and Google Meet.';
$string['room_create_disabled'] = 'This site does not create Google Meet rooms. Enter the link of a room in the activity settings.';
$string['room_create_failed'] = 'Google did not create the room. Try again in a moment.';
$string['room_create_filter'] = 'The recording filter of the activity will be emptied. If you need it, write it again in the settings as the organiser.';
$string['room_create_login'] = 'Google asks you to log in again and to allow access to Google Calendar.';
$string['room_create_login_first'] = 'Log in to your Google account to create the room. That account becomes the organiser.';
$string['room_create_noclass'] = 'Every session of this activity is over or cancelled. Somebody who edits the activity has to add a session date in its settings before the room is created.';
$string['room_create_notyours'] = 'Only the organiser of the activity or a site administrator can create it.';
$string['room_create_own'] = 'Create a room for this activity';
$string['room_create_rules'] = 'The room starts with these meeting rules, which its organiser can change afterwards:';
$string['room_create_setup'] = 'The Google service of this site is not ready to create rooms. Tell the site administrator that the Google Calendar API has to be enabled.';
$string['room_created'] = 'The room is ready, and you are its organiser.';
$string['room_created_syncoff'] = 'Auto-sync is off in this activity, so its recordings only arrive when you use "Sync with Google Drive". To have them arrive by themselves, somebody who edits the activity fills in "Auto-sync hours after session end" in its settings.';
$string['room_enter_live'] = 'LIVE · Join the class';
$string['room_enter_soon'] = 'Join the live class';
$string['room_enter_teacher'] = 'Prepare the live class · Join';
$string['room_next_class'] = 'Next class: {$a}';
$string['room_none'] = 'This activity has no Google Meet room yet. Students cannot join the class.';
$string['room_notice'] = 'Google Meet room';
$string['room_notready'] = 'The room of this class is not ready yet.';
$string['room_settings'] = 'Edit the activity settings';
$string['room_shared'] = 'Another activity uses the same Google Meet room, and this activity has no event of its own in Google Calendar. If each one should have its own room, create a room for this activity.';
$string['room_teacher_note'] = 'Available to teaching staff to prepare the live class.';
$string['roomcreator'] = 'Organiser:';
$string['roomlater'] = 'Create the room later';
$string['roomlater_help'] = 'Saves the activity without a Google Meet room. Until the room is created, students see the dates but cannot join.

**When to use it**

- To prepare the activity for a colleague: whoever creates the room on the activity page becomes its organiser, with their own Google account.
- When Google does not answer and the activity has to be ready now.

**Example**: you add the class of July in May and leave the room for later. The teacher of that month opens the activity, clicks "Create the room" and is the organiser.';
$string['roomname'] = 'Room name';
$string['roomsettings'] = 'Room settings';
$string['roomsettings_denied'] = 'Only the organiser of the room can open its settings, once the room exists.';
$string['roomunavailable'] = 'The live class room is not available. Ask your teacher to check the room link.';
$string['roomurl'] = 'Room URL';
$string['roomurl_caution'] = 'If the room URL changes, the next syncs look for the recordings of the new room, and the ones already listed stay. If the organiser changes, the next syncs search the Google Drive of the new one; the recordings already listed stay, and one that is later deleted in the other Google Drive has to be removed here by hand.';
$string['roomurl_desc'] = 'The room is created and its URL filled in when you save.';
$string['schedule_next_badge'] = 'Next';
$string['schedule_sync_note'] = 'Schedule set by the teaching team.';
$string['schedule_title'] = 'Class schedule';
$string['scheduletimezone'] = 'The dates and times of this activity are in its own timezone, {$a->schedule}. Your timezone is {$a->yours}.';
$string['search_match_notes'] = 'Match in notes';
$string['search_match_summary'] = 'Match in summary';
$string['search_match_topics'] = 'Match in topics';
$string['search_match_transcript'] = 'Match in transcript';
$string['servicenotenabled'] = 'Google refused the request. Make sure the Google Calendar API, the Google Drive API and the Google Meet API are enabled in the Google Cloud project.';
$string['sessionexpired'] = 'Your Google session expired before the activity was saved. Log in again.';
$string['sessionwindow_invalid'] = 'Enter whole minutes from 0 to {$a}, or leave it empty to use the site value.';
$string['sessionwindowafter'] = 'Session window: minutes after the end';
$string['sessionwindowafter_activity'] = 'Session window: minutes after the end';
$string['sessionwindowafter_activity_help'] = 'How many minutes after the scheduled end of a session a recording can start and still belong to it.

* **Empty**: the site value, now {$a} minutes, shown in grey in the field.
* **0 to 720**: a margin only for this activity.

**When to use each one**

* The site value works for most activities: leave it empty.
* Classes often start late or are resumed after a long break: a larger number.
* The same room is used for something else right after class: a smaller number.

**Example**: with 180, a recording started at 21:30 still belongs to a class scheduled until 20:00.';
$string['sessionwindowafter_desc'] = 'How many minutes after the scheduled end of a session a recording can start and still belong to it, from 0 to 720. Each activity can set its own margin.

**Example**: with 180, a recording started at 21:30 still belongs to a class scheduled until 20:00.';
$string['sessionwindowbefore'] = 'Session window: minutes before the start';
$string['sessionwindowbefore_activity'] = 'Session window: minutes before the start';
$string['sessionwindowbefore_activity_help'] = 'How many minutes before a scheduled session a Google Meet recording can start and still belong to it.

* **Empty**: the site value, now {$a} minutes, shown in grey in the field.
* **0 to 720**: a margin only for this activity.

**When to use each one**

* The site value works for most activities: leave it empty.
* The teacher opens the room and starts recording long before class: a larger number.

**Example**: with 60, a recording started at 18:10 belongs to the 19:00 class, and one started at 17:50 does not. When two sessions could claim a recording, the one that starts nearest gets it.';
$string['sessionwindowbefore_desc'] = 'How many minutes before a scheduled session a Google Meet recording can start and still belong to it, from 0 to 720. Each activity can set its own margin.

**Example**: with 60, a recording started at 18:10 belongs to the 19:00 class, and one started at 17:50 does not.

When two sessions could claim a recording, the one that starts nearest gets it.';
$string['show'] = 'Show';
$string['stalerecurrence_body'] = 'The activity "{$a->activity}" in course "{$a->course}" still has {$a->futurecount} future session(s) scheduled, but its last recording was on {$a->lastrecording}. If its live classes have ended, close the series by setting "Repeat until" to a past date here: {$a->editurl}';
$string['stalerecurrence_body_html'] = 'The activity "<strong>{$a->activity}</strong>" in course "<strong>{$a->course}</strong>" still has <strong>{$a->futurecount}</strong> future session(s) scheduled, but its last recording was on <strong>{$a->lastrecording}</strong>.<br>If its live classes have ended, close the series by setting <em>Repeat until</em> to a past date: <a href="{$a->editurl}">edit the activity</a>.';
$string['stalerecurrence_editlink'] = 'Edit the activity';
$string['stalerecurrence_enabled'] = 'Alert about abandoned series';
$string['stalerecurrence_enabled_desc'] = 'Checks every week and sends the site administrators one message for each activity found. Only activities that already had a recording are checked, so one that is never recorded raises no alert.';
$string['stalerecurrence_heading'] = 'Abandoned series alerts';
$string['stalerecurrence_heading_desc'] = 'Tells the site administrators about activities that still have sessions scheduled but stopped having recordings, a sign that the classes ended and nobody closed the series.';
$string['stalerecurrence_renotifydays'] = 'Re-notify after (days)';
$string['stalerecurrence_renotifydays_desc'] = 'How many days the administrators wait for a new message about an activity that is still in the same state. A new recording clears the alert.

**Example**: with 28, a series nobody closed is reported about once a month.';
$string['stalerecurrence_subject'] = 'A Google Meet series of classes looks abandoned: {$a->activity}';
$string['stalerecurrence_task'] = 'Check for abandoned Google Meet series';
$string['stalerecurrence_weeks'] = 'Weeks without recording';
$string['stalerecurrence_weeks_desc'] = 'How many weeks can go by without a new recording, with sessions still scheduled, before the activity is reported.

**Example**: with 3, a weekly class last recorded on 1 March is reported in the first check after 22 March. Use a number longer than your longest break.';
$string['strftimedmy'] = '%a. %d %b. %Y';
$string['strftimedmyhm'] = '%a. %d %b. %Y %H:%M';
$string['strftimehm'] = '%H:%M';
$string['subscriberecordings'] = 'Get alerts';
$string['subtitlelanguage'] = 'Subtitle language';
$string['subtitlelanguage_desc'] = 'The language of the automatic captions to fetch from Google Drive when a recording has no transcript from Google Meet. Use the code Google uses for the language spoken in the classes. If the field is empty, es is used.

**Example**: en for English, es for Spanish, pt-BR for Brazilian Portuguese.

It has an effect only when yt-dlp is installed.';
$string['sync_already_running'] = 'Sync already in progress. Try again in a few minutes.';
$string['sync_enrichment_queued'] = 'Transcripts, notes and permissions are being processed in the background.';
$string['sync_help_title'] = 'How sync works';
$string['sync_info'] = '<p>Google needs some time after class to save the recording in the organiser\'s Google Drive: at least 10 minutes, and hours when it is long. A recording that has not arrived yet appears in a later sync.</p>
<p>What the sync does with a recording that is already here:</p>
<ul>
    <li>You moved it to the trash or deleted it: it does not come back.</li>
    <li>Its file was deleted in Google Drive: it goes to the trash here, and returns if the file is restored there.</li>
</ul>
<p>If a recording is in the organiser\'s Google Drive and the sync does not find it, an organiser who edits the recordings can use "Link a recording from Drive".</p>
<p>If the class was not recorded, check the free space in the organiser\'s Google Drive and in the organisation\'s, and see <a href="https://support.google.com/meet/answer/9308681" target="_blank" rel="noopener">how to record a meeting in the Google help.</a></p>';
$string['sync_new_recordings'] = '{$a} new recording(s) added';
$string['sync_no_changes'] = 'Sync complete. {$a} recording(s) already up to date';
$string['sync_no_recordings_found'] = 'Sync complete. No recordings found in Google Drive for this meeting';
$string['sync_notloggedin'] = 'Log in to your Google account to sync the Google Meet recordings with Moodle';
$string['sync_recordings_pending'] = 'Google is still preparing the recording of {$a} class(es). Sync again in a few minutes.';
$string['sync_reload'] = 'Reload to see the changes';
$string['sync_restored_recordings'] = '{$a} recording(s) restored from trash';
$string['sync_settings'] = 'Sync settings';
$string['sync_status_failed'] = 'The Google Drive sync failed. Try again; if it keeps failing, ask a site administrator to check the Google connection.';
$string['sync_status_notlinked'] = 'Your Google account is not linked (or its access has expired). Link it again and retry.';
$string['sync_status_nouser'] = 'The user who requested the sync no longer exists.';
$string['sync_status_queued'] = 'Sync queued. It will start in the background in a moment; you can keep working.';
$string['sync_status_requesting'] = 'Requesting the sync…';
$string['sync_status_running'] = 'Syncing with Google Drive…';
$string['sync_status_stale'] = 'The previous sync did not finish (the background task did not run). You can request it again.';
$string['sync_trashed_recordings'] = '{$a} recording(s) moved to trash';
$string['sync_updated_recordings'] = '{$a} recording(s) updated';
$string['syncproblem_gone'] = 'The organiser\'s Moodle account does not exist, is suspended, or cannot be told apart from another one with the same email. An administrator, or a teacher who takes over with their own Google account, can change the organiser email in the activity settings.';
$string['syncproblem_group'] = 'The organiser is not in the group of this activity. Add them to the group, or change the organiser email in the activity settings.';
$string['syncproblem_left'] = 'The organiser is no longer active in the course. Enrol them again, or change the organiser email in the activity settings.';
$string['syncproblem_nocapability'] = 'The organiser is not allowed to sync recordings in this activity. Check their role in the course.';
$string['syncproblem_noorganiser'] = 'The activity has no organiser. Create its room on the activity page, or enter the organiser email in the activity settings.';
$string['syncproblem_notlinked'] = 'The organiser\'s Google account is not linked to Moodle, or the link has expired. The organiser needs to open the activity and log in to Google.';
$string['syncproblem_otheraccount'] = 'The organiser linked a Google account that is not the one of this activity. They need to open the activity and log in to Google with the organiser email.';
$string['syncproblem_outage'] = 'Google did not answer for many days.';
$string['syncretryinterval'] = 'Retry interval (seconds)';
$string['syncretryinterval_desc'] = 'How many seconds Moodle waits between two attempts to find the recording of the same session. At least 60; when Google cannot be reached, the wait is never under 6 hours.

**Example**: 10800 is three hours. A shorter interval helps only when recordings usually appear soon after class.';
$string['syncwithgoogledrive'] = 'Sync with Google Drive';
$string['task_apply_meeting_rules'] = 'Apply the meeting rules of an activity to its Google Meet room';
$string['task_calendar_delete_event'] = 'Delete the Google Calendar event of a deleted Google Meet activity';
$string['task_calendar_update_event'] = 'Update the Google Calendar event of an edited Google Meet activity';
$string['task_forget_attendance_passes'] = 'Delete old entries and exits from the attendance';
$string['task_purge_trash'] = 'Purge expired recordings from the trash';
$string['task_recognise_account'] = 'Look for a person in the classes already read';
$string['task_sync_guest_list'] = 'Update the guests of a meeting';
$string['task_sync_guest_lists'] = 'Keep the guests of the meetings up to date';
$string['task_sync_recordings'] = 'Sync Google Meet recordings requested by a teacher';
$string['task_update_recording_sharing'] = 'Share or unshare recordings on Google Drive';
$string['thereisnorecordingtoshow'] = 'There are no recorded classes yet.';
$string['timeahead'] = 'A series of sessions cannot be longer than one year. Adjust the first and the last date.';
$string['timedate'] = '%d/%m/%Y %H:%M';
$string['timestamp_seek_aria'] = 'Jump to {$a} in the video';
$string['to'] = 'to';
$string['today'] = 'Today';
$string['transcript_search_count'] = '{$a} matches';
$string['transcript_search_label'] = 'Search the transcript';
$string['transcript_search_match_aria'] = 'Match: jump to {$a} in the video';
$string['transcript_search_none'] = 'No matches';
$string['transcript_search_placeholder'] = 'Search the transcript… (Enter: next match)';
$string['trash_purge_dateformat'] = '%d/%m';
$string['trashretentiondays'] = 'Trash retention (days)';
$string['trashretentiondays_desc'] = 'How many days a recording that a person moved to the trash stays there before it is deleted for good.

* **0**: never deleted automatically.
* **1 or more**: after that many days its AI analysis, viewing progress, practice answers, materials and practice questions go too. Questions used elsewhere, such as in a quiz, are hidden instead.

**Example**: with 30, a recording trashed on 1 March can be restored until 31 March.

The file stays in Google Drive, and the sync does not bring the recording back. Recordings the sync itself moved to the trash, because their file was gone from Google Drive, are never deleted automatically.';
$string['unlinkrecording'] = 'Unlink recording';
$string['unlinkrecording_confirm'] = 'Unlink this recording from the activity? Its AI analysis, viewing progress, practice answers and materials will also be removed. The file stays in Google Drive, and the sync will not bring it back to this activity; the organiser can link it again.';
$string['unsubscriberecordings'] = 'Stop alerts';
$string['upcomingevents'] = 'Upcoming sessions';
$string['url'] = 'Room URL';
$string['url_failed'] = 'Enter a valid Google Meet URL';
$string['url_help'] = 'The Google Meet address where the class takes place.

* In a new activity with your Google account connected, Moodle creates the room and fills in the address when you save.
* Without a connected account, paste the address of a room you created in Google Meet.
* In an existing activity, only the organiser or a site administrator can change it. The next syncs then look for recordings of the new room, and the recordings already listed stay.

**Example**: https://meet.google.com/aaa-aaaa-aaa';
$string['visible'] = 'Visible';
$string['week'] = 'week(s)';
$string['ytdlppath'] = 'yt-dlp path';
$string['ytdlppath_desc'] = 'The full path of yt-dlp, an optional program that fetches the automatic captions of a recording from Google Drive when Google Meet left no transcript.

* **Empty**: Moodle looks for it in the PATH of the server.
* **A path**: that program is used, if it can be run; otherwise the PATH is searched.

**Example**: /usr/local/bin/yt-dlp

Only administrators should be able to write to that file, because Moodle runs it: never use /tmp. Without yt-dlp, a recording with no transcript is analysed only when a teacher pastes one or uses "Transcribe from video".';
