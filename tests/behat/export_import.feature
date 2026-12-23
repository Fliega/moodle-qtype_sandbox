@qtype @qtype_sandbox
Feature: Export and import sandbox questions
  As a teacher
  In order to reuse sandbox questions
  I need to export them to Moodle XML and import them again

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
      | questioncategory | qtype   | name  | template |
      | Test questions   | sandbox | Query | query    |

  Scenario: Export a sandbox question
    When I am on the "Course 1" "core_question > course question export" page logged in as teacher
    And I set the field "id_format_xml" to "1"
    And I press "Export questions to file"
    Then following "click here" should download a file that:
      | Has mimetype                 | text/xml      |
      | Contains text in xml element | sql_query     |
      | Contains text in xml element | Think of NULL. |
    And I log out

  @javascript @_file_upload
  Scenario: Import a sandbox question
    When I am on the "Course 1" "core_question > course question import" page logged in as teacher
    And I set the field "id_format_xml" to "1"
    And I upload "question/type/sandbox/tests/fixtures/sandbox_questions.xml" file to "Import" filemanager
    And I press "id_submitbutton"
    Then I should see "Parsing questions from import file."
    And I should see "Importing 1 questions from file"
    And I press "Continue"
    And I should see "Imported query"
