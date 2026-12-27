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

namespace mod_googlemeet\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_googlemeet\google_people;
use mod_googlemeet\local\google_account_links;
use mod_googlemeet\local\google_accounts;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/offline_issuer.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/google_people.php');
/**
 * The Google accounts of a person in the privacy tools: they are of the person, not of an activity.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
#[CoversClass(google_account_links::class)]
final class google_account_privacy_test extends \core_privacy\tests\provider_testcase {
    use google_people;

    /** @var \stdClass Person with an account and the mark of a removed one. */
    private \stdClass $pat;
    /** @var \stdClass Person with an account. */
    private \stdClass $sam;

    /**
     * Two people with accounts.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->configure_attendance_site();
        $this->pat = $this->getDataGenerator()->create_user();
        $this->sam = $this->getDataGenerator()->create_user();
        $this->give_account((int)$this->pat->id, '501');
        $this->give_account((int)$this->pat->id, google_account_links::mark('502'), ['email' => null, 'timeremoved' => 1700000001,
            'source' => google_accounts::SOURCE_LOGIN, 'timecreated' => 1700000001]);
        $this->give_account((int)$this->sam->id, '503');
    }

    /**
     * Rows left of each person.
     *
     * @return int[]
     */
    private function left(): array {
        return [count($this->accounts_of((int)$this->pat->id)), count($this->accounts_of((int)$this->sam->id))];
    }

    /**
     * Every column of the table is declared, and the component is still compliant.
     */
    public function test_the_table_is_declared(): void {
        global $DB;
        $fields = [];
        foreach (provider::get_metadata(new collection('mod_googlemeet'))->get_collection() as $item) {
            if ($item instanceof database_table && $item->get_name() === google_accounts::TABLE) {
                $fields = array_keys($item->get_privacy_fields());
            }
        }
        $this->assertEqualsCanonicalizing(array_diff(array_keys($DB->get_columns(google_accounts::TABLE)), ['id']), $fields);
        $this->assertTrue((new \core_privacy\manager())->component_is_compliant('mod_googlemeet'));
    }

    /**
     * The accounts are found in the context of their person, and nowhere else.
     */
    public function test_where_the_accounts_are_found(): void {
        $context = \context_user::instance($this->pat->id);
        $this->assertEquals([$context->id], provider::get_contexts_for_userid((int)$this->pat->id)->get_contextids());
        $this->assertSame(
            [],
            provider::get_contexts_for_userid((int)$this->getDataGenerator()->create_user()->id)->get_contextids()
        );
        $userlist = new userlist($context, 'mod_googlemeet');
        provider::get_users_in_context($userlist);
        $this->assertEquals([$this->pat->id], $userlist->get_userids());
    }

    /**
     * A person receives their accounts, the removed one as the mark that is left, and nothing of others.
     */
    public function test_the_export(): void {
        $context = \context_user::instance($this->pat->id);
        $this->export_context_data_for_user((int)$this->pat->id, $context, 'mod_googlemeet');
        $data = writer::with_context($context)->get_data([get_string('googleaccount_title', 'googlemeet')]);
        $this->assertSame(['501', google_account_links::mark('502')], array_column($data->accounts, 'googleid'));
        $this->assertSame(['account501@example.com', null], array_column($data->accounts, 'email'));
        $this->assertSame('', $data->accounts[0]['timeremoved']);
        $this->assertNotSame('', $data->accounts[1]['timeremoved']);

        // Asked for the context of somebody else, it tells nothing.
        writer::reset();
        $other = \context_user::instance($this->sam->id);
        provider::export_user_data(new approved_contextlist($this->pat, 'mod_googlemeet', [$other->id]));
        $this->assertFalse(writer::with_context($other)->has_any_data());
    }

    /**
     * Each of the three erasures deletes the rows of the person, marks included, and only in their own context.
     */
    public function test_the_erasures(): void {
        $context = \context_user::instance($this->pat->id);
        $other = \context_user::instance($this->sam->id);
        provider::delete_data_for_user(new approved_contextlist($this->pat, 'mod_googlemeet', [$other->id]));
        provider::delete_data_for_users(new approved_userlist($other, 'mod_googlemeet', [$this->pat->id]));
        provider::delete_data_for_all_users_in_context(\context_system::instance());
        $this->assertSame([2, 1], $this->left());

        provider::delete_data_for_user(new approved_contextlist($this->pat, 'mod_googlemeet', [$context->id]));
        $this->assertSame([0, 1], $this->left());
        $this->give_account((int)$this->pat->id, '501');
        provider::delete_data_for_users(new approved_userlist($context, 'mod_googlemeet', [$this->pat->id, $this->sam->id]));
        $this->assertSame([0, 1], $this->left());
        $this->give_account((int)$this->pat->id, '501');
        provider::delete_data_for_all_users_in_context($context);
        $this->assertSame([0, 1], $this->left());
    }
}
