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

namespace mod_googlemeet\local;

use mod_googlemeet\client;
use mod_googlemeet\helper;
use mod_googlemeet\local\attendance\scope_exception;
use stdClass;

/**
 * Act on Google in a background task as the organiser of an activity, with the account the activity names and no other.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class organiser_client {
    /** @var string The organiser has no Google link that can do this. */
    public const NOPERMISSION = 'nopermission';

    /** @var string There is no organiser, or the linked account is another one. */
    public const FAILED = 'failed';

    /** @var string Google knows the account and said no. */
    public const REFUSED = 'refused';

    /** @var callable|null Test seam: fn(): client, called as the impersonated organiser. */
    private static $factory = null;

    /**
     * Override how the organiser's Google client is built (PHPUnit only).
     *
     * @param callable|null $factory fn(): client, null restores the default.
     * @return void
     */
    public static function set_factory(?callable $factory): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('organiser_client::set_factory() is for unit tests only.');
        }
        self::$factory = $factory;
    }

    /**
     * Run a callback as the organiser, with their Google client.
     *
     * @param stdClass $who Activity record, or its organiser recorded elsewhere (creatoruserid, creatoremail).
     * @param callable $callback fn(client $client): void.
     * @return string '' when it was done, else the constant that says why not.
     * @throws \Exception When Google may answer later.
     */
    public static function run(stdClass $who, callable $callback): string {
        $organiser = creator::resolve($who);
        if (!$organiser) {
            return self::FAILED;
        }
        // Until the callback runs, what fails is the account.
        $status = self::FAILED;
        $impersonation = impersonation::begin($organiser);
        try {
            $client = self::$factory !== null ? (self::$factory)() : new client();
            if (!$client->enabled || !$client->check_login()) {
                return self::NOPERMISSION;
            }
            $email = (string)$client->get_email();
            if ($email === '') {
                throw new \core\oauth2\rest_exception('503: Google did not say which account is linked');
            }
            if (!creator::same_email($email, (string)$who->creatoremail)) {
                return self::FAILED;
            }
            $status = self::REFUSED;
            $callback($client);
            return '';
        } catch (scope_exception $e) {
            return self::NOPERMISSION;
        } catch (\Exception $e) {
            if (helper::is_infrastructure_error($e) || helper::is_quota_error($e)) {
                throw $e;
            }
            if (preg_match('/insufficient authentication scopes/i', $e->getMessage())) {
                return self::NOPERMISSION;
            }
            mtrace('mod_googlemeet: Google said no: ' . sync_log::mask_emails(log_text::one_line($e->getMessage())));
            return $status;
        } finally {
            impersonation::end($impersonation);
        }
    }
}
