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
 * The Google accounts the attendance recognises a person by: see them, connect one, remove one.
 *
 * Connecting is four steps: the person asks (a post), Google asks which account and sends them back through core's callback,
 * the page shows the address, and the person confirms (a post). Only the last one stores anything.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\output\notification;
use mod_googlemeet\local\google_account_access;
use mod_googlemeet\local\google_account_links;
use mod_googlemeet\local\google_account_proof;
use mod_googlemeet\local\google_accounts;
use mod_googlemeet\output\accounts_page;

require_once(__DIR__ . '/../../config.php');

$userid = optional_param('userid', 0, PARAM_INT);
$cmid = optional_param('cmid', 0, PARAM_INT);

$PAGE->set_url(google_account_access::page_url($cmid, $userid));
require_login(null, false);

$userid = $userid ?: (int)$USER->id;
google_account_access::require_page($userid);
$user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], '*', MUST_EXIST);
$own = $userid === (int)$USER->id;
$pageurl = google_account_access::page_url($cmid, $own ? 0 : $userid);

$say = static function (string $string, string $type) use ($pageurl): void {
    redirect($pageurl, get_string($string, 'googlemeet'), null, $type);
};

// Back from Google. Its answer goes from the address to the session, and what it writes about an error is not shown.
$code = optional_param('oauth2code', '', PARAM_RAW);
if ($own && ($code !== '' || optional_param('error', '', PARAM_RAW) !== '')) {
    require_sesskey();
    if ($code === '') {
        google_account_proof::forget();
    }
    if ($code === '' || !google_account_proof::receive($code, $cmid)) {
        $say('googleaccount_notconfirmed', notification::NOTIFY_ERROR);
    }
    redirect($pageurl);
}

// What the page itself asks for. Only a post does anything, and whoever looks after another person only removes.
$action = data_submitted() ? optional_param('action', '', PARAM_ALPHA) : '';
if ($action !== '') {
    require_sesskey();
    if (!$own && $action !== 'remove') {
        throw new moodle_exception('googleaccount_notyours', 'googlemeet');
    }
    try {
        if ($action === 'remove') {
            $stays = google_account_links::remove($userid, required_param('account', PARAM_INT));
            $say($stays ? 'googleaccount_removed_here' : 'googleaccount_removed', notification::NOTIFY_SUCCESS);
        }
        if ($action === 'cancel') {
            google_account_proof::forget();
            $say('googleaccount_cancelled', notification::NOTIFY_INFO);
        }
        if (!google_accounts::available()) {
            $say('googleaccount_unavailable', notification::NOTIFY_ERROR);
        }
        if ($action === 'connect') {
            redirect(google_account_proof::start($cmid));
        }
        if ($action === 'confirm') {
            $proof = google_account_proof::take(optional_param('proof', '', PARAM_ALPHANUM));
            if (!$proof) {
                $say('googleaccount_expired', notification::NOTIFY_ERROR);
            }
            google_account_links::connect($userid, $proof->issuerid, $proof->sub, $proof->email);
            $say('googleaccount_connected', notification::NOTIFY_SUCCESS);
        }
    } catch (moodle_exception $e) {
        if (!in_array($e->errorcode, ['googleaccount_taken', 'googleaccount_busy', 'googleaccount_gone'], true)) {
            throw $e;
        }
        $say($e->errorcode, notification::NOTIFY_ERROR);
    }
}

$title = get_string('googleaccount_title', 'googlemeet');
$PAGE->set_context(context_user::instance($userid));
$PAGE->set_pagelayout('standard');
$PAGE->set_title($title);
$PAGE->set_heading(fullname($user));
$PAGE->navbar->add(get_string('profile'), new moodle_url('/user/profile.php', ['id' => $userid]));
$PAGE->navbar->add($title);

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo $OUTPUT->render(new accounts_page(
    $user,
    $own,
    google_accounts::of_user($userid),
    $own ? google_account_proof::pending() : null,
    $own && google_accounts::available(),
    $cmid
));
echo $OUTPUT->footer();
