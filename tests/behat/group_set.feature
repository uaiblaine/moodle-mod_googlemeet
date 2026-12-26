@mod @mod_googlemeet
Feature: Google Meet activities for all the groups of a course
  In order to give each group its own class without filling in the settings again
  As a teacher who coordinates the groups
  I need to add the activities that are missing and see all of them side by side

  Background:
    Given an offline Google issuer is configured for googlemeet
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | editor1  | Editing   | Teacher  | editor1@example.com  |
      | teacher1 | Evening   | Teacher  | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname | enablecompletion |
      | Course 1 | C1        | 1                |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | editor1  | C1     | editingteacher |
      | teacher1 | C1     | teacher        |
    And the following "groups" exist:
      | name     | course | idnumber |
      | Morning  | C1     | G1       |
      | Evening  | C1     | G2       |
      | Saturday | C1     | G3       |
    And the following "group members" exist:
      | user     | group |
      | teacher1 | G2    |
    And the following "activities" exist:
      | activity   | name            | intro           | course | idnumber | url                                  | creatoremail        | eventid | eventdate    | starthour | endhour | completion |
      | googlemeet | Algebra Morning | Bring your book | C1     | gm1      | https://meet.google.com/abc-defg-hij | editor1@example.com | ZXZlbnQ | ##tomorrow## | 10        | 11      | 1          |

  @javascript
  Scenario: The activities of the other groups are added from the first one
    Given I am on the "Algebra Morning" "googlemeet activity editing" page logged in as "editor1"
    And I set the field "Who this activity is for" to "Morning"
    And I press "Save and display"
    And I follow "See the activities of all groups"
    And I should see "Algebra Morning" in the "Morning" "table_row"
    And I should see "Ready" in the "Morning" "table_row"
    And I should see "Evening" in the "region-main" "region"
    When I click on "Add activities for these groups" "link"
    # Nothing is chosen for the person.
    And I press "Add activities"
    And I should see "Choose at least one group"
    And I should not see "Room name"
    # Core's "select all" shows what is about to be added.
    And I follow "Select all/none"
    And I should see "Room name" in the "Saturday" "fieldset"
    And I set the field "Add an activity for this group" in the "Saturday" "fieldset" to "0"
    And I should not see "Room name" in the "Saturday" "fieldset"
    Then the field "Room name" in the "Evening" "fieldset" matches value "Algebra Evening"
    And I set the field with xpath "(//select[starts-with(@name, 'starthour_')])[1]" to "19"
    And I set the field with xpath "(//select[starts-with(@name, 'endhour_')])[1]" to "20"
    And I press "Add activities"
    And I should see "Activities added, still without a room: Evening"
    And I should see "No room yet" in the "Evening" "table_row"
    And I should see "19:00" in the "Evening" "table_row"
    And I should see "Saturday" in the "region-main" "region"
    And "Saturday" "table_row" should not exist
    # The teacher of the group has the activity and not the page.
    And I am on the "Algebra Evening" "googlemeet activity" page logged in as "teacher1"
    And I should see "Bring your book"
    And I should see "For the group Evening"
    And I should not see "See the activities of all groups"

  @javascript
  Scenario: Whoever makes the activity of one group a condition of the course is told
    Given I am on the "Algebra Morning" "googlemeet activity editing" page logged in as "editor1"
    And I set the field "Who this activity is for" to "Morning"
    And I press "Save and return to course"
    And I navigate to "Course completion" in current page administration
    And I click on "Condition: Activity completion" "link"
    And I set the field "- Algebra Morning" to "1"
    When I press "Save changes"
    Then I should see "Nobody outside that group can complete the course."
    # Said once there, and for as long as it is true on the page of the groups.
    And I am on the "Course 1" course page
    And I should not see "Nobody outside that group can complete the course."
    And I am on the "Algebra Morning" "googlemeet activity" page
    And I follow "See the activities of all groups"
    And I should see "Nobody outside that group can complete the course."
    And I follow "Open \"Course completion\""
    And I should see "Condition: Activity completion"

  @javascript
  Scenario: A change of one activity is applied to the activity of another group
    Given I am on the "Algebra Morning" "googlemeet activity editing" page logged in as "editor1"
    And I set the field "Who this activity is for" to "Morning"
    And I press "Save and display"
    And I follow "See the activities of all groups"
    And I click on "Add activities for these groups" "link"
    And I set the field "Add an activity for this group" in the "Evening" "fieldset" to "1"
    And I press "Add activities"
    And I am on the "Algebra Morning" "googlemeet activity editing" page
    And I set the field "Description" to "Bring a calculator"
    And I press "Save and display"
    And I follow "See the activities of all groups"
    When I follow "Apply a change to the other groups"
    And I click on "Description" "link" in the "region-main" "region"
    And I should see "Bring a calculator"
    And I should see "This description is replaced: \"Bring your book\"" in the "Evening" "table_row"
    # What somebody else wrote is only replaced by who ticks it.
    And I press "Apply to the ticked groups"
    And I should see "Choose at least one group"
    And I set the field "Select all" to "1"
    And I press "Apply to the ticked groups"
    Then I should see "Changed: Algebra Evening."
    And I should see "There is no change of this activity to apply to the other groups now."
    And I am on the "Algebra Evening" "googlemeet activity" page
    And I should see "Bring a calculator"
