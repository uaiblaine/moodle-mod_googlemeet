@mod @mod_googlemeet
Feature: Creating the room of a Google Meet activity later
  In order to prepare a class before it has a room
  As a teacher
  I need to save the activity without one and be told what is missing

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

  @javascript
  Scenario: A teacher leaves the room for later and students read that it is not ready
    Given I log in as "teacher1"
    And I add a googlemeet activity to course "Course 1" section "1"
    And I set the following fields to these values:
      | Room name             | Class without a room |
      | eventdate[day]        | ##tomorrow##%d##     |
      | eventdate[month]      | ##tomorrow##%B##     |
      | eventdate[year]       | ##tomorrow##%Y##     |
      | starthour             | 10                   |
      | endhour               | 11                   |
      | Create the room later | 1                    |
    And I should not see "Organiser email"
    When I press "Save and display"
    Then I should see "This activity has no Google Meet room yet"
    And I should see "Log in to your Google account to create the room"
    # The activity can be edited while it waits.
    And I am on the "Class without a room" "googlemeet activity editing" page
    And I set the field "Room name" to "Renamed class"
    And I press "Save and display"
    And I should see "This activity has no Google Meet room yet"
    And I am on the "Renamed class" "googlemeet activity" page logged in as student1
    And I should see "The room of this class is not ready yet"
    And I should not see "Create the room"
