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

  @javascript
  Scenario: A teacher pairs an unmatched participant with an absent student
    Given the googlemeet "Live class" has a read session with the unmatched participant "Visitante Gmail"
    And I am on the "Live class" "googlemeet activity" page logged in as teacher1
    And I navigate to "Participation" in current page administration
    And I click on "Classes" "link" in the ".googlemeet-part-tabs" "css_element"
    And I click on "Open" "link" in the ".googlemeet-part-grid" "css_element"
    And I should see "Visitante Gmail" in the ".googlemeet-attendance-table" "css_element"
    When I click on "Pair participants" "link"
    And I click on "Sofia Ausente" "radio"
    And I click on "Visitante Gmail" "radio"
    And I press "Pair"
    Then I should see "Participant linked."
    And I should see "Sofia Ausente" in the ".googlemeet-attendance-matched" "css_element"
    And I click on "Back to the session" "link"
    And I should see "Attended" in the ".googlemeet-attendance-table" "css_element"
    And I should not see "Did not attend" in the ".googlemeet-attendance-table" "css_element"

  @javascript
  Scenario: A teacher moves a participant matched by name to another student
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | student2 | Sofia     | Homonima | student2@example.com |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student2 | C1     | student |
    And the googlemeet "Live class" has a read session with the participant "Sofia Ausente" matched by name with "student1"
    And I am on the "Live class" "googlemeet activity" page logged in as teacher1
    And I navigate to "Participation" in current page administration
    And I click on "Classes" "link" in the ".googlemeet-part-tabs" "css_element"
    And I click on "Open" "link" in the ".googlemeet-part-grid" "css_element"
    When I click on "Pair participants" "link"
    And I should see "by name" in the ".googlemeet-attendance-matched" "css_element"
    And I should see "student2@example.com"
    And I click on "Move to another student" "link" in the "Sofia Ausente" "table_row"
    And I press "Move"
    Then I should see "Choose the student this participant really is."
    When I click on "Sofia Homonima" "radio"
    And I press "Move"
    Then I should see "Participant moved to the chosen student."
    And I should see "Sofia Homonima" in the ".googlemeet-attendance-matched" "css_element"
    And I should see "linked by hand" in the ".googlemeet-attendance-matched" "css_element"
    And I should see "Sofia Ausente" in the ".googlemeet-attendance-pair" "css_element"
