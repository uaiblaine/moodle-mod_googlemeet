@mod @mod_googlemeet
Feature: Editing a Google Meet activity
  In order to change a scheduled class
  As a teacher
  I need to save the activity settings without an error

  Background:
    Given an offline Google issuer is configured for googlemeet
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | One      | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And the following "activities" exist:
      | activity   | name       | course | idnumber | creatoremail         |
      | googlemeet | Live class | C1     | gm1      | teacher1@example.com |

  Scenario: A teacher saves the settings of an existing activity
    Given I am on the "Live class" "googlemeet activity editing" page logged in as teacher1
    When I set the field "Room name" to "Live class renamed"
    And I press "Save and display"
    Then I should see "Live class renamed"
    And I should not see "Call to undefined function"
