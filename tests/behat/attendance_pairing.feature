@mod @mod_googlemeet
Feature: Pair a Meet participant with an absent student
  In order to record the attendance of a student who joined with another Google account
  As a teacher
  I need to pair the unmatched Meet participant with the student who did not attend

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | One      | teacher1@example.com |
      | student1 | Sofia     | Ausente  | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following config values are set as admin:
      | attendanceenabled | 1 | googlemeet |
    And the following "activities" exist:
      | activity   | name       | course | idnumber |
      | googlemeet | Live class | C1     | gm1      |
    And the googlemeet "Live class" has a read session with the unmatched participant "Visitante Gmail"

  @javascript
  Scenario: A teacher pairs an unmatched participant with an absent student
    Given I am on the "Live class" "googlemeet activity" page logged in as teacher1
    And I navigate to "Attendance" in current page administration
    And I click on "View" "link" in the ".googlemeet-attendance-sessions" "css_element"
    And I should see "Visitante Gmail" in the ".googlemeet-attendance-table" "css_element"
    When I click on "Pair participants" "link"
    And I click on "Sofia Ausente" "radio"
    And I click on "Visitante Gmail" "radio"
    And I press "Pair"
    Then I should see "Participant linked."
    And I should see "Sofia Ausente" in the ".googlemeet-attendance-paired" "css_element"
    And I click on "Back to the session" "link"
    And I should see "Attended" in the ".googlemeet-attendance-table" "css_element"
    And I should not see "Did not attend" in the ".googlemeet-attendance-table" "css_element"
