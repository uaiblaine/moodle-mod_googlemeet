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
 * Plugin administration pages are defined here.
 *
 * @package     mod_googlemeet
 * @category    admin
 * @copyright   2020 Rone Santos <ronefel@hotmail.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Sync status page: autosync failures, stuck AI analyses, failed Calendar updates and last syncs.
if ($hassiteconfig) {
    $ADMIN->add('modsettings', new admin_externalpage(
        'mod_googlemeet_status',
        get_string('adminstatus', 'googlemeet'),
        new moodle_url('/mod/googlemeet/admin_status.php'),
        'moodle/site:config'
    ));
}

if ($ADMIN->fulltree) {
    // Link to the sync status page from the plugin settings.
    $settings->add(new admin_setting_heading(
        'googlemeet/adminstatus_heading',
        '',
        $OUTPUT->render_from_template('mod_googlemeet/google_admin_status_link', [
            'url' => (new moodle_url('/mod/googlemeet/admin_status.php'))->out(false),
        ])
    ));


    $options = [''];
    $issuers = \core\oauth2\api::get_all_issuers();

    foreach ($issuers as $issuer) {
        // Plain spelling: admin_setting_configselect escapes its options itself.
        $options[$issuer->get('id')] = format_string(
            $issuer->get('name'),
            true,
            ['context' => context_system::instance(), 'escape' => false]
        );
    }

    $settings->add(new admin_setting_configselect(
        'googlemeet/issuerid',
        get_string('issuerid', 'googlemeet'),
        get_string('issuerid_desc', 'googlemeet'),
        0,
        $options
    ));

    $settings->add(new admin_setting_configcheckbox(
        'googlemeet/notify',
        get_string('notify', 'googlemeet'),
        get_string('notify_desc', 'googlemeet'),
        1
    ));

    $minutes = [];
    for ($i = 0; $i <= 120; $i = $i + 5) {
        $minutes[$i] = $i;
    }

    $settings->add(new admin_setting_configselect(
        'googlemeet/minutesbefore',
        get_string('minutesbefore', 'googlemeet'),
        get_string('minutesbefore_desc', 'googlemeet'),
        10,
        $minutes
    ));

    // Activity-form default for the second, earlier reminder (0 = off).
    $settings->add(new admin_setting_configselect(
        'googlemeet/notifyhoursbefore',
        get_string('notifyhoursbefore', 'googlemeet'),
        get_string('notifyhoursbefore_desc', 'googlemeet'),
        24,
        \mod_googlemeet\local\reminders::hours_options()
    ));

    $settings->add(new admin_setting_confightmleditor(
        'googlemeet/emailcontent',
        get_string('emailcontent', 'googlemeet'),
        get_string('emailcontent_desc', 'googlemeet'),
        get_string('emailcontent_default', 'googlemeet'),
        PARAM_RAW
    ));

    $settings->add(new admin_setting_configtext(
        'googlemeet/autosynchours_default',
        get_string('autosynchours_default', 'googlemeet'),
        get_string('autosynchours_default_desc', 'googlemeet'),
        4,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'googlemeet/maxsyncattempts',
        get_string('maxsyncattempts', 'googlemeet'),
        get_string('maxsyncattempts_desc', 'googlemeet'),
        3,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'googlemeet/syncretryinterval',
        get_string('syncretryinterval', 'googlemeet'),
        get_string('syncretryinterval_desc', 'googlemeet'),
        10800,
        PARAM_INT
    ));

    // Where the sync looks for recordings and how far around a session it looks
    // ({@see \mod_googlemeet\local\recording_locator}). The Meet source widens the OAuth scopes.
    $settings->add(new admin_setting_configmulticheckbox(
        'googlemeet/recordingsources',
        get_string('recordingsources', 'googlemeet'),
        get_string('recordingsources_desc', 'googlemeet'),
        [
            \mod_googlemeet\local\recording_locator::SOURCE_MEETAPI => 1,
            \mod_googlemeet\local\recording_locator::SOURCE_DRIVESEARCH => 1,
        ],
        [
            \mod_googlemeet\local\recording_locator::SOURCE_MEETAPI => get_string('recordingsource_meetapi', 'googlemeet'),
            \mod_googlemeet\local\recording_locator::SOURCE_DRIVESEARCH => get_string('recordingsource_drivesearch', 'googlemeet'),
        ]
    ));

    // Minutes from 0 to recording_locator::WINDOW_MAX_MINUTES (720): both margins together stay within
    // the 24 hours a Meet meeting can last.
    $windowpattern = '/^(?:[0-9]|[1-9][0-9]|[1-6][0-9]{2}|7[01][0-9]|720)$/';
    $settings->add(new admin_setting_configtext(
        'googlemeet/sessionwindowbefore',
        get_string('sessionwindowbefore', 'googlemeet'),
        get_string('sessionwindowbefore_desc', 'googlemeet'),
        \mod_googlemeet\local\recording_locator::DEFAULT_WINDOW_BEFORE,
        $windowpattern
    ));
    $settings->add(new admin_setting_configtext(
        'googlemeet/sessionwindowafter',
        get_string('sessionwindowafter', 'googlemeet'),
        get_string('sessionwindowafter_desc', 'googlemeet'),
        \mod_googlemeet\local\recording_locator::DEFAULT_WINDOW_AFTER,
        $windowpattern
    ));

    // A recording shorter than this, or one wholly outside the schedule, is another video of the
    // meeting ({@see \mod_googlemeet\local\recording_locator::placement()}). 0 to 60 minutes.
    $settings->add(new admin_setting_configtext(
        'googlemeet/extraminutes',
        get_string('extraminutes', 'googlemeet'),
        get_string('extraminutes_desc', 'googlemeet'),
        \mod_googlemeet\local\recording_locator::DEFAULT_EXTRA_MINUTES,
        '/^(?:[0-9]|[1-5][0-9]|60)$/'
    ));

    // Automatic recording, transcription and notes of the rooms ({@see \mod_googlemeet\local\meeting_rules}). It widens
    // the OAuth scopes with one that changes rooms, so organisers link their account again.
    $setting = new admin_setting_configcheckbox(
        'googlemeet/meetingrules',
        get_string('meetingrules', 'googlemeet'),
        get_string('meetingrules_desc', 'googlemeet'),
        0
    );
    $setting->set_updatedcallback('\\mod_googlemeet\\local\\meeting_rules::switched');
    $settings->add($setting);

    // Who can join. Off by default: it sends the addresses of the participants to Google. Both settings decide who is on
    // every guest list, so each change compares them all.
    $setting = new admin_setting_configcheckbox(
        'googlemeet/meetingaccess',
        get_string('meetingaccess', 'googlemeet'),
        get_string('meetingaccess_desc', 'googlemeet'),
        0
    );
    $setting->set_updatedcallback('\\mod_googlemeet\\local\\meeting_guests::changed_everywhere');
    $settings->add($setting);
    $setting = new admin_setting_configtext(
        'googlemeet/meetingguestlimit',
        get_string('meetingguestlimit', 'googlemeet'),
        get_string('meetingguestlimit_desc', 'googlemeet'),
        \mod_googlemeet\local\meeting_guests::LIMIT,
        '/^[1-9][0-9]{0,4}$/',
        6
    );
    $setting->set_updatedcallback('\\mod_googlemeet\\local\\meeting_guests::changed_everywhere');
    $settings->add($setting);

    // AI Features section.
    $settings->add(new admin_setting_heading(
        'googlemeet/aiheading',
        get_string('ai_settings', 'googlemeet'),
        get_string('ai_settings_desc', 'googlemeet')
    ));

    $settings->add(new admin_setting_configcheckbox(
        'googlemeet/enableai',
        get_string('enableai', 'googlemeet'),
        get_string('enableai_desc', 'googlemeet'),
        0
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'googlemeet/geminiapikey',
        get_string('geminiapikey', 'googlemeet'),
        get_string('geminiapikey_desc', 'googlemeet'),
        ''
    ));

    // Keep in step with the private constants gemini_client::DEFAULT_MODEL (this setting's default)
    // and FALLBACK_MODEL (the option labelled fallback). Product names stay untranslated; the note is a string.
    $aimodelnotes = [
        'gemini-3.5-flash' => ['Gemini 3.5 Flash', get_string('aimodel_note_default', 'googlemeet')],
        'gemini-3.1-flash-lite' => ['Gemini 3.1 Flash Lite', get_string('aimodel_note_fallback', 'googlemeet')],
        'gemini-3.1-pro-preview' => ['Gemini 3.1 Pro', get_string('aimodel_note_previewcapable', 'googlemeet')],
        'gemini-3-flash-preview' => ['Gemini 3 Flash', get_string('aimodel_note_preview', 'googlemeet')],
        'gemini-2.5-flash' => ['Gemini 2.5 Flash', get_string('aimodel_note_fast', 'googlemeet')],
        'gemini-2.5-pro' => ['Gemini 2.5 Pro', get_string('aimodel_note_capable', 'googlemeet')],
    ];
    $aimodels = [];
    foreach ($aimodelnotes as $model => [$name, $note]) {
        $aimodels[$model] = get_string('aimodel_option', 'googlemeet', (object)['name' => $name, 'note' => $note]);
    }

    $settings->add(new admin_setting_configselect(
        'googlemeet/aimodel',
        get_string('aimodel', 'googlemeet'),
        get_string('aimodel_desc', 'googlemeet'),
        'gemini-3.5-flash',
        $aimodels
    ));

    // Domain context injected into every Gemini prompt (subject area, audience, exam type).
    $settings->add(new admin_setting_configtextarea(
        'googlemeet/aicontext',
        get_string('aicontext', 'googlemeet'),
        get_string('aicontext_desc', 'googlemeet'),
        \mod_googlemeet\gemini_client::DEFAULT_AI_CONTEXT,
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configcheckbox(
        'googlemeet/ai_autogenerate',
        get_string('ai_autogenerate', 'googlemeet'),
        get_string('ai_autogenerate_desc', 'googlemeet'),
        0
    ));

    // AI summaries, key points, topics and chapters stay hidden from students until a teacher publishes them.
    // See \mod_googlemeet\local\ai_review.
    $settings->add(new admin_setting_configcheckbox(
        'googlemeet/requireaireview',
        get_string('requireaireview', 'googlemeet'),
        get_string('requireaireview_desc', 'googlemeet'),
        1
    ));

    // Gemini content-safety threshold.
    $settings->add(new admin_setting_configselect(
        'googlemeet/aisafetythreshold',
        get_string('aisafetythreshold', 'googlemeet'),
        get_string('aisafetythreshold_desc', 'googlemeet'),
        \mod_googlemeet\gemini_client::DEFAULT_SAFETY_THRESHOLD,
        [
            'BLOCK_ONLY_HIGH' => get_string('aisafetythreshold_high', 'googlemeet'),
            'BLOCK_MEDIUM_AND_ABOVE' => get_string('aisafetythreshold_medium', 'googlemeet'),
            'BLOCK_LOW_AND_ABOVE' => get_string('aisafetythreshold_low', 'googlemeet'),
            'BLOCK_NONE' => get_string('aisafetythreshold_none', 'googlemeet'),
        ]
    ));

    // Minutes in "processing" before an analysis is shown as stuck and the cleanup marks it failed;
    // read through ai_service::get_stuck_threshold(), which never goes below MIN_STUCK_MINUTES.
    $settings->add(new admin_setting_configtext(
        'googlemeet/aistuckminutes',
        get_string('aistuckminutes', 'googlemeet'),
        get_string('aistuckminutes_desc', 'googlemeet'),
        \mod_googlemeet\ai_service::DEFAULT_STUCK_MINUTES,
        PARAM_INT
    ));

    // When enabled, synced recordings get "anyone with the link" read access on Google Drive so
    // students (not the Drive owner) can play the embedded player; disabled, only the owner can play them.
    $settings->add(new admin_setting_configcheckbox(
        'googlemeet/makerecordingspublic',
        get_string('makerecordingspublic', 'googlemeet'),
        get_string('makerecordingspublic_desc', 'googlemeet'),
        1
    ));

    // Language code used when extracting Google Drive auto-generated subtitles
    // (e.g. es, en, pt-BR). PARAM_ALPHANUMEXT allows the regional-variant hyphen.
    $settings->add(new admin_setting_configtext(
        'googlemeet/subtitlelanguage',
        get_string('subtitlelanguage', 'googlemeet'),
        get_string('subtitlelanguage_desc', 'googlemeet'),
        'es',
        PARAM_ALPHANUMEXT
    ));

    $settings->add(new admin_setting_configtext(
        'googlemeet/ytdlppath',
        get_string('ytdlppath', 'googlemeet'),
        get_string('ytdlppath_desc', 'googlemeet'),
        '',
        PARAM_RAW_TRIMMED
    ));

    // Abandoned-recurrence alerts.
    $settings->add(new admin_setting_heading(
        'googlemeet/stalerecurrence_heading',
        get_string('stalerecurrence_heading', 'googlemeet'),
        get_string('stalerecurrence_heading_desc', 'googlemeet')
    ));

    $settings->add(new admin_setting_configcheckbox(
        'googlemeet/stalerecurrence_enabled',
        get_string('stalerecurrence_enabled', 'googlemeet'),
        get_string('stalerecurrence_enabled_desc', 'googlemeet'),
        1
    ));

    $settings->add(new admin_setting_configtext(
        'googlemeet/stalerecurrence_weeks',
        get_string('stalerecurrence_weeks', 'googlemeet'),
        get_string('stalerecurrence_weeks_desc', 'googlemeet'),
        3,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'googlemeet/stalerecurrence_renotifydays',
        get_string('stalerecurrence_renotifydays', 'googlemeet'),
        get_string('stalerecurrence_renotifydays_desc', 'googlemeet'),
        28,
        PARAM_INT
    ));

    // Days a trashed recording is kept before the purge_trash task deletes it (0 = never).
    $settings->add(new admin_setting_configtext(
        'googlemeet/trashretentiondays',
        get_string('trashretentiondays', 'googlemeet'),
        get_string('trashretentiondays_desc', 'googlemeet'),
        30,
        PARAM_INT
    ));

    // Real attendance from the Google Meet REST API (off by default; each activity also opts in).
    $settings->add(new admin_setting_heading(
        'googlemeet/attendance_heading',
        get_string('attendance_heading', 'googlemeet'),
        get_string('attendance_heading_desc', 'googlemeet')
    ));
    $attendancesetting = new admin_setting_configcheckbox(
        'googlemeet/attendanceenabled',
        get_string('attendanceenabled', 'googlemeet'),
        get_string('attendanceenabled_desc', 'googlemeet'),
        0
    );
    $settings->add($attendancesetting);

    // Days each entry and exit is kept before forget_attendance_passes empties it (0 = always). Digits only: a
    // negative number would read as "always".
    $settings->add(new admin_setting_configtext(
        'googlemeet/attendancepassdays',
        get_string('attendancepassdays', 'googlemeet'),
        get_string('attendancepassdays_desc', 'googlemeet'),
        \mod_googlemeet\local\attendance\service::DEFAULT_PASS_DAYS,
        '/^\d{1,5}$/'
    ));
}
