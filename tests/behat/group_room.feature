@mod @mod_googlemeet
Feature: A Google Meet activity for one group
  In order to give each group its own class and recordings
  As a teacher
  I need to say which group an activity is for and let its teacher set up the room

  Background:
    Given an offline Google issuer is configured for googlemeet
    And the following config values are set as admin:
      | meetingrules | 1 | googlemeet |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | editor1  | Editing   | Teacher  | editor1@example.com  |
      | teacher1 | Morning   | Teacher  | teacher1@example.com |
      | teacher2 | Evening   | Teacher  | teacher2@example.com |
      | student1 | Morning   | Student  | student1@example.com |
      | student2 | Evening   | Student  | student2@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | editor1  | C1     | editingteacher |
      | teacher1 | C1     | teacher        |
      | teacher2 | C1     | teacher        |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
    And the following "groups" exist:
      | name    | course | idnumber |
      | Morning | C1     | G1       |
      | Evening | C1     | G2       |
    And the following "group members" exist:
      | user     | group |
      | teacher1 | G1    |
      | student1 | G1    |
      | teacher2 | G2    |
      | student2 | G2    |
    And the following "activities" exist:
      | activity   | name          | intro           | course | idnumber | url                                  | creatoremail         | eventid | eventdate    | starthour | endhour |
      | googlemeet | Algebra class | Bring your book | C1     | gm1      | https://meet.google.com/abc-defg-hij | teacher1@example.com | ZXZlbnQ | ##tomorrow## | 10        | 11      |

  Scenario: An activity is given to a group, whose teacher sets up its room
    Given I am on the "Algebra class" "googlemeet activity editing" page logged in as "editor1"
    And I set the field "Who this activity is for" to "Evening"
    And I press "Save and display"
    And I should see "The meeting is in the Google account of its organiser, who is not in this group"
    And I set the field "Who this activity is for" to "Morning"
    When I press "Save and display"
    Then I should see "For the group Morning"
    # The other group: a teacher reads the name and enters nowhere, a student sees nothing.
    And I am on the "Course 1" course page logged in as "teacher2"
    And I should see "Algebra class" in the "region-main" "region"
    And "Algebra class" "link" should not exist in the "region-main" "region"
    And I am on the "Algebra class" "googlemeet activity" page
    And I should see "This activity is only for one group of the course, and you are not in it"
    And I should not see "Bring your book"
    And I am on the "Course 1" course page logged in as "student2"
    And I should not see "Algebra class" in the "region-main" "region"
    # The group, and the teacher who holds its room.
    And I am on the "Algebra class" "googlemeet activity" page logged in as "student1"
    And I should see "For the group Morning"
    And I should see "Bring your book"
    And I should not see "Room settings"
    And I am on the "Algebra class" "googlemeet activity" page logged in as "teacher1"
    And I navigate to "Room settings" in current page administration
    And I set the field "Record automatically" to "On"
    And I press "Save changes"
    And I should see "Changes saved"
    And I navigate to "Room settings" in current page administration
    And the field "Record automatically" matches value "On"
