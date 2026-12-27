@qtype @qtype_sandbox @javascript
Feature: Automatic saving of sandbox answers in a quiz
  In order to keep my answer when the browser is closed
  As a student
  I need the quiz to save answers that the workbench has filled in

  Background:
    Given the following "users" exist:
      | username |
      | student  |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user    | course | role    |
      | student | C1     | student |
    And the following "activities" exist:
      | activity | name   | course | idnumber |
      | quiz     | Quiz 1 | C1     | quiz1    |
    And the following "question categories" exist:
      | contextlevel    | reference | name           |
      | Activity module | quiz1     | Test questions |
    And the following config values are set as admin:
      | autosaveperiod | 1 | quiz |

  Scenario: A command added from the terminal is saved
    Given the following "questions" exist:
      | questioncategory | qtype   | name | template |
      | Test questions   | sandbox | Log  | read     |
    And quiz "Quiz 1" contains the following questions:
      | question | page |
      | Log      | 1    |
    And user "student" has started an attempt at quiz "Quiz 1"
    When I am on the "Quiz 1" "mod_quiz > View" page logged in as "student"
    And I press "Continue your attempt"
    And I click on ".qsb-terminal-input" "css_element"
    And I type "ls -a"
    And I press the enter key
    # Typing in the terminal has already started one save.
    And I wait "4" seconds
    And I click on "Add last command to answer" "button"
    Then the quiz should save the sandbox answer "ls -a" by itself
