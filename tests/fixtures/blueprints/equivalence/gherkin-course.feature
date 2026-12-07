@mod @mod_forum
Feature: Forum reproduction setup
  The setup of a tracker issue, in the standard Moodle Behat syntax.

  Background:
    Given the following "categories" exist:
      | name        | idnumber | category |
      | Department  | DEPT     | 0        |
      | Engineering | ENG      | DEPT     |
    And the following "courses" exist:
      | fullname | shortname | category | numsections |
      | Course 1 | C1        | ENG      | 3           |

  Scenario: Teacher and student in a course with a forum
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | One      | teacher1@example.com |
      | student1 | Student   | One      | student1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following "activities" exist:
      | activity | name       | course | section | idnumber |
      | forum    | Test forum | C1     | 1       | forum1   |
    And the following config values are set as admin:
      | enablecompletion | 1 |        |
      | maxbytes         | 0 | assign |
    And I log in as "teacher1"
    When I am on the "Test forum" "forum activity" page
    Then I should see "Test forum"
