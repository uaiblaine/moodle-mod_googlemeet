@mod @mod_googlemeet
Feature: See what each student did in the classes and in the recordings
  In order to help who is falling behind
  As a teacher
  I need to find those students and what they missed

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | One      | teacher1@example.com |
      | student1 | Sofia     | Ausente  | student1@example.com |
      | student2 | Bruno     | Presente | student2@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           | timestart      |
      | teacher1 | C1     | editingteacher | ##1 year ago## |
      | student1 | C1     | student        | ##1 year ago## |
      | student2 | C1     | student        | ##1 year ago## |
    And the following config values are set as admin:
      | attendanceenabled | 1 | googlemeet |
    And the following "activities" exist:
      | activity   | name       | course | idnumber |
      | googlemeet | Live class | C1     | gm1      |
    And the googlemeet "Live class" has a read session with the participant "Bruno Presente" matched by name with "student2"

  Scenario: A teacher finds who never came, sees their classes and comes back to the same list
    Given I am on the "Live class" "googlemeet activity" page logged in as teacher1
    And I navigate to "Participation" in current page administration
    And I should see "0 of 1" in the "Sofia Ausente" "table_row"
    And I should see "1 of 1" in the "Bruno Presente" "table_row"
    When I click on "See who they are: No activity in 14 days" "link"
    Then I should see "Sofia Ausente" in the ".googlemeet-part-grid" "css_element"
    And I should not see "Bruno Presente" in the ".googlemeet-part-grid" "css_element"
    When I click on "See classes" "link" in the "Sofia Ausente" "table_row"
    Then I should see "Did not attend" in the ".googlemeet-part-grid" "css_element"
    When I click on "All students" "link"
    Then I should not see "Bruno Presente" in the ".googlemeet-part-grid" "css_element"
    When I click on "Clear filters" "link"
    Then I should see "Bruno Presente" in the ".googlemeet-part-grid" "css_element"

  @javascript
  Scenario: A teacher chooses the columns and they stay
    Given I am on the "Live class" "googlemeet activity" page logged in as teacher1
    And I navigate to "Participation" in current page administration
    And I should not see "student1@example.com"
    When I click on "Columns" "text" in the ".googlemeet-part-bar" "css_element"
    And I set the field "Email address" to "1"
    And I press "Show these columns"
    Then I should see "student1@example.com" in the "Sofia Ausente" "table_row"
    When I click on "Classes" "link" in the ".googlemeet-part-tabs" "css_element"
    And I click on "Students" "link" in the ".googlemeet-part-tabs" "css_element"
    Then I should see "student1@example.com" in the "Sofia Ausente" "table_row"
