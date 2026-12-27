@qtype @qtype_sandbox
Feature: Create and edit sandbox questions
  As a teacher
  In order to test SQL and command line skills
  I need to create sandbox questions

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

  Scenario: Create an SQL query question
    When I am on the "Course 1" "core_question > course question bank" page logged in as teacher
    And I add a "SQL and terminal sandbox" question filling the form with:
      | Question name           | Top customers                                                     |
      | Question text           | List the customers from Berlin.                                   |
      | Mode                    | SQL: write a query                                                |
      | Reference solution      | SELECT name FROM customers WHERE city = 'Berlin'                  |
      | id_datasetseed_0        | CREATE TABLE customers (name TEXT, city TEXT); INSERT INTO customers VALUES ('Ann', 'Berlin'), ('Bob', 'Rome'); |
    Then I should see "Top customers"

  Scenario: The reference solution must pass on every dataset
    When I am on the "Course 1" "core_question > course question bank" page logged in as teacher
    And I add a "SQL and terminal sandbox" question filling the form with:
      | Question name           | Broken                                  |
      | Question text           | List the customers.                     |
      | Mode                    | SQL: write a query                      |
      | Reference solution      | SELECT name FROM nosuchtable            |
      | id_datasetseed_0        | CREATE TABLE customers (name TEXT);     |
    Then I should see "Visible dataset: SQL error: no such table: nosuchtable"
    And I set the field "Reference solution" to "SELECT name FROM [<b>gone</b>]"
    And I press "Test seeds and reference solution"
    And I should see "no such table: <b>gone</b>"
    And I set the field "Reference solution" to "SELECT name FROM customers"
    And I press "id_submitbutton"
    And I should see "Broken"

  @javascript
  Scenario: Test the seeds without saving the question
    When I am on the "Course 1" "core_question > course question bank" page logged in as teacher
    And I press "Create a new question ..."
    And I set the field "item_qtype_sandbox" to "1"
    And I click on "Add" "button" in the "Choose a question type to add" "dialogue"
    And I set the following fields to these values:
      | Question name      | Seed check                                                  |
      | Question text      | Count the rows.                                             |
      | Reference solution | SELECT COUNT(*) AS n FROM t                                 |
      | id_datasetseed_0   | CREATE TABLE t (a INT); INSERT INTO t VALUES (1), (2), (3); |
    And I press "Test seeds and reference solution"
    Then I should see "Results of the reference solution"
    And I should see "3" in the "[data-region='qsb-reference']" "css_element"

  @javascript
  Scenario: The form stays open when the session has ended
    Given the following "questions" exist:
      | questioncategory | qtype   | name  | template |
      | Test questions   | sandbox | Query | query    |
    And I am on the "Query" "core_question > edit" page logged in as teacher
    And I set the field "Question name" to "Paid in the city"
    When the session behind the sandbox form ends
    And I press "Test seeds and reference solution"
    Then I should see "The session has been logged out or has expired."
    And the field "Question name" matches value "Paid in the city"

  @javascript
  Scenario: Upload a CSV file into an SQL seed
    When I am on the "Course 1" "core_question > course question bank" page logged in as teacher
    And I press "Create a new question ..."
    And I set the field "item_qtype_sandbox" to "1"
    And I click on "Add" "button" in the "Choose a question type to add" "dialogue"
    And I set the following fields to these values:
      | Question name      | Upload                                                      |
      | Question text      | Count the people.                                           |
      | Reference solution | SELECT COUNT(*) AS everyone, COUNT(city) AS known FROM people |
    And I choose "tests/fixtures/people.csv" in the "Upload .sql or .csv" sandbox file picker
    Then I should see "Added people.csv to the seed."
    And I press "Test seeds and reference solution"
    And I should see "Results of the reference solution"
    And I should see "everyone" in the "[data-region='qsb-reference']" "css_element"
    And I should see "3" in the "[data-region='qsb-reference']" "css_element"
    And I should see "2" in the "[data-region='qsb-reference']" "css_element"

  @javascript
  Scenario: Build a file with an owner in a shell seed
    When I am on the "Course 1" "core_question > course question bank" page logged in as teacher
    And I press "Create a new question ..."
    And I set the field "item_qtype_sandbox" to "1"
    And I click on "Add" "button" in the "Choose a question type to add" "dialogue"
    And I set the following fields to these values:
      | Question name      | Owners                            |
      | Question text      | Who owns the log?                 |
      | Mode               | Terminal: investigate and extract |
      | Reference solution | stat -c %U:%G /srv/app.log        |
    And I click on "Add a file" "button"
    And I set the field "Path" in the ".qsb-seedpanel" "css_element" to "/srv/app.log"
    And I set the field "Content" in the ".qsb-seedpanel" "css_element" to "started"
    And I set the field "Owner" in the ".qsb-seedpanel" "css_element" to "root;rm"
    And I click on "Add to the seed" "button"
    And I should see "The owner is a user name or user:group"
    And I set the field "Owner" in the ".qsb-seedpanel" "css_element" to "www-data:adm"
    And I click on "Add to the seed" "button"
    And I press "Test seeds and reference solution"
    Then I should see "www-data:adm" in the "[data-region='qsb-reference']" "css_element"

  Scenario: Edit an existing question
    Given the following "questions" exist:
      | questioncategory | qtype   | name    | template |
      | Test questions   | sandbox | Repair  | repair   |
    When I am on the "Repair" "core_question > edit" page logged in as teacher
    And I set the field "Question name" to "Repair the key"
    And I press "id_submitbutton"
    Then I should see "Repair the key"
