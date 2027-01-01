@qtype @qtype_sandbox
Feature: Work through a quiz with sandbox questions
  In order to hand in my queries and commands without losing work
  As a student
  I need each question to keep its own data, and the solution to stay hidden until it is released

  Background:
    Given the following config values are set as admin:
      | isolation | inprocess | qtype_sandbox |
    And the following "users" exist:
      | username | firstname | lastname |
      | milan    | Milan     | Kovac    |
    And the following "courses" exist:
      | fullname    | shortname |
      | Databases 1 | DB1       |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | milan | DB1    | student |
    And the following "activities" exist:
      | activity | name | course | questionsperpage | rightanswerclosed | rightanswerimmediately | rightansweropen |
      | quiz     | Lab  | DB1    | 0                | 0                 | 0                      | 0               |
    And the following "question categories" exist:
      | contextlevel    | reference | name           |
      | Activity module | Lab       | Test questions |
    And the following "questions" exist:
      | questioncategory | qtype   | name   | template |
      | Test questions   | sandbox | Change | change   |
      | Test questions   | sandbox | Query  | query    |
      | Test questions   | sandbox | Log    | read     |
    And quiz "Lab" contains the following questions:
      | question | page |
      | Change   | 1    |
      | Query    | 1    |
      | Log      | 2    |

  @javascript
  Scenario: Two questions on one page, a change of the page, a deleted answer and a review without the solution
    Given I am on the "Lab" "quiz activity" page logged in as "milan"
    And I press "Attempt quiz"
    And I set the field "SQL statements" to "DELETE FROM t WHERE id = 1"
    And I click on "Run" "button" in the ".qsb-workbench[data-mode='sql_dml']" "css_element"
    And I should see "Statement 1 ran." in the ".qsb-workbench[data-mode='sql_dml']" "css_element"
    And I set the field "SQL query" to "SELECT name FROM t"
    And I click on "Run" "button" in the ".qsb-workbench[data-mode='sql_query']" "css_element"
    # The other question has a table of the same name, with three rows.
    And I should see "3 rows" in the ".qsb-workbench[data-mode='sql_query'] .qsb-results" "css_element"
    When I press "Next page"
    And I set the field "Command" to "echo 2"
    And I press "Previous page"
    Then the field "SQL statements" matches value "DELETE FROM t WHERE id = 1"
    And the field "SQL query" matches value "SELECT name FROM t"
    And I set the field "SQL query" to ""
    And I press "Next page"
    And the field "Command" matches value "echo 2"
    And I press "Finish attempt ..."
    And I press "Submit all and finish"
    And I click on "Submit all and finish" "button" in the "Submit all your answers and finish?" "dialogue"
    And I should see "0 of 1 tests passed"
    And I should see "1 of 2 tests passed"
    And I should not see "Model solution"
    And I should not see "a = 5"
    And I should not see "grep -c error"
