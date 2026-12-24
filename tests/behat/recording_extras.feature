@mod @mod_googlemeet @javascript
Feature: Other videos of a meeting
  In order to keep wrong-link and camera-left-on recordings away from the class recordings
  As a teacher
  I need the other videos of the meeting listed apart and a way to move one to the class recordings

  Background:
    Given an offline Google issuer is configured for googlemeet
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | One      | teacher1@example.com |
      | student1 | Student   | One      | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following "activities" exist:
      | activity   | name       | course | idnumber |
      | googlemeet | Live class | C1     | gm1      |
    And the following "mod_googlemeet > recordings" exist:
      | googlemeet | name           | createdtime | placement | visible |
      | Live class | Tema 1 intro   | 1700000000  | main      | 1       |
      | Live class | Camera left on | 1700010000  | extra     | 0       |

  Scenario: A student does not see a hidden extra
    Given I am on the "Live class" "googlemeet activity" page logged in as student1
    Then I should see "Tema 1 intro"
    And I should not see "Other videos of this meeting"
    And I should not see "Camera left on"

  Scenario: A teacher moves an extra to the class recordings and students then see it
    Given I am on the "Live class" "googlemeet activity" page logged in as teacher1
    And I should see "Other videos of this meeting"
    When I click on ".googlemeet-recording-extras summary" "css_element"
    And I click on "Actions" "button" in the ".googlemeet-recording-extras" "css_element"
    And I click on "Show as a class recording" "button" in the ".googlemeet-recording-extras" "css_element"
    Then I should see "Camera left on" in the ".googlemeet-recordings-listview" "css_element"
    And ".googlemeet-recording-extras" "css_element" should not exist
    And I am on the "Live class" "googlemeet activity" page logged in as student1
    And I should see "Camera left on" in the ".googlemeet-recordings-listview" "css_element"
