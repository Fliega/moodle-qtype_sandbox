@qtype @qtype_sandbox
Feature: Preview SQL sandbox questions
  As a teacher
  In order to check that my SQL questions work for students
  I need to run queries in the workbench and have them graded

  Background:
    Given the following config values are set as admin:
      | isolation | inprocess | qtype_sandbox |
    And the following "users" exist:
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
      | Test questions   | sandbox | Query  | query    |
      | Test questions   | sandbox | Change | change   |

  @javascript
  Scenario: Run a query in the browser and submit it
    When I am on the "Query" "core_question > preview" page logged in as teacher
    Then I should see "Run" in the ".qsb-toolbar" "css_element"
    And I set the field "SQL query" to "SELECT name FROM t WHERE city <> 'Rome' AND paid IS NOT NULL"
    And I click on "Run" "button" in the ".qsb-toolbar" "css_element"
    And I should see "Ann" in the ".qsb-results" "css_element"
    And I should see "Bob" in the ".qsb-results" "css_element"
    And I should not see "Cem" in the ".qsb-results" "css_element"
    And I press "Submit and finish"
    And I should see "2 of 2 tests passed"
    And I should see "Mark 1.00 out of 1.00"

  @javascript
  Scenario: Errors and reset in the browser engine
    When I am on the "Change" "core_question > preview" page logged in as teacher
    And I set the field "SQL statements" to "DROP TABLE t"
    And I click on "Run" "button" in the ".qsb-toolbar" "css_element"
    And I set the field "SQL statements" to "SELECT * FROM t"
    And I click on "Run" "button" in the ".qsb-toolbar" "css_element"
    Then I should see "no such table: t" in the ".qsb-results" "css_element"
    And I click on "Reset" "button" in the ".qsb-toolbar" "css_element"
    And I click on "Run" "button" in the ".qsb-toolbar" "css_element"
    And I should see "2" in the ".qsb-results" "css_element"
    And I set the field "SQL statements" to "ATTACH DATABASE 'x' AS x"
    And I click on "Run" "button" in the ".qsb-toolbar" "css_element"
    And I should see "is not allowed in this sandbox" in the ".qsb-results" "css_element"

  Scenario: A partly right answer is graded on the server without JavaScript
    When I am on the "Query" "core_question > preview" page logged in as teacher
    And I set the field "SQL query" to "SELECT name FROM t WHERE city <> 'Rome'"
    And I press "Submit and finish"
    Then I should see "1 of 2 tests passed"
    And I should see "Think of NULL."
    And I should see "Partially correct"

  Scenario: A changed database state is graded
    When I am on the "Change" "core_question > preview" page logged in as teacher
    And I set the field "SQL statements" to "UPDATE t SET a = 5 WHERE id = 1"
    And I press "Submit and finish"
    Then I should see "Mark 1.00 out of 1.00"

  @javascript
  Scenario: Complete names, count, time and sort results in the editor
    When I am on the "Query" "core_question > preview" page logged in as teacher
    And I click on "SQL query" "field"
    And I type "SELECT na"
    Then I should see "name" in the ".qsb-complete" "css_element"
    And I press the enter key
    And the field "SQL query" matches value "SELECT name"
    And I should see "1" in the ".qsb-gutter" "css_element"
    And I set the field "SQL query" to "SELECT name, paid FROM t"
    And I click on "Run" "button" in the ".qsb-toolbar" "css_element"
    And I should see "3 rows" in the ".qsb-results .qsb-rowcount" "css_element"
    And I should see "ms" in the ".qsb-results .qsb-timer" "css_element"
    And "Ann" "text" should appear before "Cem" "text" in the ".qsb-results" "css_element"
    And I click on "paid" "button" in the ".qsb-results" "css_element"
    And I click on "paid" "button" in the ".qsb-results" "css_element"
    And "Cem" "text" should appear before "Ann" "text" in the ".qsb-results" "css_element"
