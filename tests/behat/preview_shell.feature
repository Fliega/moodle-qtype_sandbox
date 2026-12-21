@qtype @qtype_sandbox
Feature: Preview terminal sandbox questions
  As a teacher
  In order to check that my command line questions work for students
  I need to use the terminal and have the commands graded

  Background:
    Given the following "users" exist:
      | username |
      | teacher  |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | teacher | C1     | editingteacher |
    And the following "question categories" exist:
      | contextlevel | reference | name           |
      | Course       | C1        | Test questions |
    And the following "questions" exist:
      | questioncategory | qtype   | name   | template |
      | Test questions   | sandbox | Read   | read     |
      | Test questions   | sandbox | Repair | repair   |

  @javascript
  Scenario: Use the terminal and copy the last command into the answer
    When I am on the "Read" "core_question > preview" page logged in as teacher
    And I click on ".qsb-terminal-input" "css_element"
    And I type "grep -c error app.log"
    And I press the enter key
    Then I should see "2" in the ".qsb-terminal-output" "css_element"
    And I click on "Add last command to answer" "button"
    And the field with xpath "//textarea[contains(@class, 'qsb-code')]" matches value "grep -c error app.log"
    And I press "Submit and finish"
    And I should see "2 of 2 tests passed"
    And I should see "Mark 1.00 out of 1.00"

  @javascript
  Scenario: Run the answer in the terminal and reset the files
    When I am on the "Repair" "core_question > preview" page logged in as teacher
    And I set the field with xpath "//textarea[contains(@class, 'qsb-code')]" to "rm key"
    And I click on "Run answer" "button"
    And I click on ".qsb-terminal-input" "css_element"
    And I type "cat key"
    And I press the enter key
    Then I should see "No such file or directory" in the ".qsb-terminal-output" "css_element"
    And I click on "Reset" "button" in the ".qsb-toolbar" "css_element"
    And I click on ".qsb-terminal-input" "css_element"
    And I type "ls -l key"
    And I press the enter key
    And I should see "-rw-r--r--" in the ".qsb-terminal-output" "css_element"

  Scenario: A wrong repair is graded without JavaScript
    When I am on the "Repair" "core_question > preview" page logged in as teacher
    And I set the field with xpath "//textarea[contains(@class, 'qsb-code')]" to "chmod 644 key"
    And I press "Submit and finish"
    Then I should see "does not have the expected permissions"
    And I should see "Mark 0.00 out of 1.00"
