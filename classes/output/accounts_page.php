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

namespace mod_googlemeet\output;

use mod_googlemeet\local\google_account_access;
use mod_googlemeet\local\google_accounts;

/**
 * Body of accounts.php below the heading: template context for mod_googlemeet/accounts_page.
 *
 * The page script decides who may do what; this class only formats. Every value is returned plain, for Mustache to escape
 * once, but the question of a removal, which core's dialogue prints as HTML.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class accounts_page implements \renderable, \templatable {
    /**
     * Constructor.
     *
     * @param \stdClass $user Whose accounts.
     * @param bool $own Whether they are the viewer's.
     * @param \stdClass[] $accounts {@see google_accounts::of_user()}.
     * @param \stdClass|null $pending Account waiting for the person to confirm it (email and key).
     * @param bool $canconnect Whether the viewer may connect an account.
     * @param int $cmid Activity to go back to, 0 for none.
     */
    public function __construct(
        /** @var \stdClass Whose accounts. */
        protected \stdClass $user,
        /** @var bool Whether they are the viewer's. */
        protected bool $own,
        /** @var \stdClass[] The accounts. */
        protected array $accounts,
        /** @var \stdClass|null Account waiting for the person to confirm it. */
        protected ?\stdClass $pending,
        /** @var bool Whether the viewer may connect an account. */
        protected bool $canconnect,
        /** @var int Activity to go back to. */
        protected int $cmid
    ) {
    }

    /**
     * Export for template.
     *
     * @param \renderer_base $output Renderer.
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        $back = google_account_access::back_link($this->cmid);
        $accounts = array_map($this->account(...), $this->accounts);
        return [
            'formaction' => (new \moodle_url('/mod/googlemeet/accounts.php'))->out(false),
            'sesskey' => sesskey(),
            'cmid' => $this->cmid,
            'userid' => $this->own ? 0 : (int)$this->user->id,
            'intro' => $this->intro(),
            'pending' => $this->pending ? [
                'question' => get_string('googleaccount_confirm_text', 'googlemeet', $this->pending->email),
                'key' => $this->pending->key,
            ] : null,
            'hasaccounts' => (bool)$accounts,
            'accounts' => $accounts,
            'canremove' => (bool)array_filter($accounts, static fn(array $account): bool => $account['id'] > 0),
            'none' => $this->own && !$this->pending ? get_string('googleaccount_none', 'googlemeet') : '',
            'canconnect' => $this->canconnect && !$this->pending,
            'connectlabel' => get_string($accounts ? 'googleaccount_connect_another' : 'googleaccount_connect', 'googlemeet'),
            'unavailable' => $this->own && !$this->canconnect,
            'backlabel' => $back ? get_string('googleaccount_back', 'googlemeet', $back->name) : '',
            'backurl' => $back->url ?? '',
        ];
    }

    /**
     * What the page is for, by whom it is read and what there is on it.
     *
     * @return string '' where the lines below say it all.
     */
    private function intro(): string {
        if ($this->own) {
            return $this->canconnect ? get_string('googleaccount_intro', 'googlemeet') : '';
        }
        $used = array_filter(
            $this->accounts,
            static fn(\stdClass $account): bool => $account->state === google_accounts::STATE_USED
        );
        return get_string(
            $used ? 'googleaccount_intro_other' : 'googleaccount_intro_other_none',
            'googlemeet',
            fullname($this->user)
        );
    }

    /**
     * The other people who have an account, for who may look after them.
     *
     * @param int[] $userids Users.
     * @return array[] name and url.
     */
    private function others(array $userids): array {
        global $DB;

        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        $users = $DB->get_records_list('user', 'id', $userids, 'id', $fields);
        return array_values(array_map(static fn(\stdClass $user): array => [
            'name' => fullname($user),
            'url' => google_account_access::page_url(0, (int)$user->id)->out(false),
        ], array_filter($users, static fn(\stdClass $user): bool => google_account_access::may_manage((int)$user->id))));
    }

    /**
     * One account.
     *
     * @param \stdClass $account Account of {@see google_accounts::of_user()}.
     * @return array
     */
    private function account(\stdClass $account): array {
        $when = $account->time ? userdate($account->time, get_string('strftimedate', 'langconfig')) : '';
        $address = $account->address !== '' ? $account->address : get_string('googleaccount_noaddress', 'googlemeet');
        return [
            'id' => $account->id,
            'address' => $address,
            'how' => match ($account->source) {
                google_accounts::SOURCE_CONNECT => get_string('googleaccount_how_connect', 'googlemeet', $when),
                google_accounts::SOURCE_LOGIN => get_string('googleaccount_how_login', 'googlemeet', $when),
                default => get_string($this->own ? 'googleaccount_how_site' : 'googleaccount_how_site_other', 'googlemeet'),
            },
            'warning' => match ($account->state) {
                google_accounts::STATE_CONTESTED => get_string(
                    $this->own ? 'googleaccount_contested' : 'googleaccount_contested_other',
                    'googlemeet'
                ),
                google_accounts::STATE_UNLINKED => get_string('googleaccount_unlinked', 'googlemeet'),
                default => '',
            },
            'others' => $this->others($account->others),
            'removequestion' => s(get_string(
                $account->inlogin ? 'googleaccount_remove_question_here' : 'googleaccount_remove_question',
                'googlemeet',
                $address
            )),
        ];
    }
}
