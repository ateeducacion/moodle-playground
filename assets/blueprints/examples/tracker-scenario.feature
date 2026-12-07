# A Moodle Tracker reproduction setup in standard Behat syntax. The playground
# provisions the Given steps; When/Then steps are listed but not run.
# See docs/tracker-scenarios.md#gherkin-scenarios.
@mod @mod_assign
Feature: Assignment reproduction

  Scenario: A course with a teacher, a student and an assignment
    Given the following "courses" exist:
      | fullname           | shortname | numsections |
      | Reproduction course | REPRO    | 3           |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Teacher   | One      |
      | student1 | Student   | One      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | REPRO  | editingteacher |
      | student1 | REPRO  | student        |
    And the following "activities" exist:
      | activity | name            | course | section |
      | assign   | Test assignment | REPRO  | 1       |
    And I log in as "teacher1"
    When I am on the "Test assignment" "assign activity" page
    Then I should see "Test assignment"
