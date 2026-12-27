<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Questions and answers for the trial with realistic data.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Twelve questions of all modes with a right, a partly right and a wrong answer each.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class qtype_sandbox_sample_data {
    /** @var string Tables of a small shop. */
    private const SHOP = "CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT NOT NULL, city TEXT);
CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INTEGER REFERENCES customers(id), total REAL, status TEXT);
INSERT INTO customers VALUES (1, 'Ann', 'Zürich'), (2, 'D''Arcy & Co', 'Genève'), (3, '李', NULL), (4, 'Zoë', 'Bern');
INSERT INTO orders VALUES (1, 1, 20.5, 'paid'), (2, 1, 9.5, 'open'), (3, 2, 100, 'paid'), (4, 3, 0.1, 'paid'),
    (5, 3, 0.2, 'paid');";

    /**
     * All questions as form data.
     *
     * @return stdClass[]
     */
    public function forms(): array {
        $forms = [];
        foreach ($this->questions() as $name => $question) {
            $forms[] = $this->form($name, $question);
        }
        return $forms;
    }

    /**
     * An answer to a question, with the values of its variables in this attempt.
     *
     * @param question_attempt $qa
     * @param string $kind right, partly, wrong or empty.
     * @return string
     */
    public function answer(question_attempt $qa, string $kind): string {
        $question = $this->questions()[$qa->get_question()->name];
        $answer = $kind === 'right' && isset($question['rightvalue']) ? $question['rightvalue'] : ($question[$kind] ?? '');
        $values = json_decode((string)$qa->get_step(0)->get_qt_var('_values'), true) ?: [];
        return \qtype_sandbox\local\variables::substitute($answer, $values);
    }

    /**
     * Mark between 0 and 1 of the partly right answer, worked out by hand from the rules in the README.
     *
     * @param string $name
     * @return float|null Null for the question a teacher grades.
     */
    public function partly(string $name): ?float {
        return $this->questions()[$name]['mark'];
    }

    /**
     * The questions, by name.
     *
     * @return array[]
     */
    private function questions(): array {
        $home = fn(string $extra = ''): string => '{"files": [{"path": "/home/student/access.log", "content": '
            . '"10.0.0.1 GET /index 200\\n10.0.0.2 GET /admin 403\\n10.0.0.1 POST /login 500\\n10.0.0.3 GET /a&b 403\\n"}'
            . $extra . ']}';
        return [
            'SQL 1: join with a total' => [
                'mode' => 'sql_query',
                'text' => 'List each customer with a paid order and the total, if total < 1000 & status = "paid".',
                'right' => "SELECT c.name, SUM(o.total) AS total\nFROM customers c JOIN orders o ON o.customer_id = c.id\n"
                    . "WHERE o.status = 'paid' AND o.total < 1000\nGROUP BY c.id",
                // The names are right in every row, the second column is missing.
                'partly' => "SELECT c.name FROM customers c JOIN orders o ON o.customer_id = c.id WHERE o.status = 'paid' "
                    . 'GROUP BY c.id',
                'wrong' => 'SELECT nothing FROM nowhere',
                'mark' => 0.5,
                'seeds' => [self::SHOP, "INSERT INTO customers VALUES (5, 'No order', 'Basel');", 'DELETE FROM orders;'],
                // An empty table gives an empty result, so the last dataset is worth half as well.
                'hints' => ['', 'Customers with 0 < n < 30 orders count too.', 'What if p<0.05 of the rows are left?'],
            ],
            'SQL 2: exact order, all or nothing' => [
                'mode' => 'sql_query',
                'text' => 'List the names by name, descending. The column is called "customer".',
                'right' => 'SELECT name AS customer FROM customers ORDER BY name DESC',
                'partly' => 'SELECT name AS customer FROM customers ORDER BY name',
                'wrong' => 'DROP TABLE customers',
                'mark' => 0.0,
                'seeds' => [self::SHOP],
                'set' => ['gradingmethod' => 'all_or_nothing', 'strictroworder' => 1, 'strictcolumnnames' => 1],
            ],
            'SQL 3: variables and rules' => [
                'mode' => 'sql_query',
                'text' => 'List the orders above {{limit}} of customers in {{city}}. Do not use SELECT *.',
                'variables' => "limit = 1..20\ncity = Zürich | Genève | Bern",
                'right' => "SELECT o.id FROM orders o JOIN customers c ON c.id = o.customer_id WHERE o.total > {{limit}} "
                    . "AND c.city = '{{city}}'",
                'partly' => "SELECT id FROM (SELECT * FROM orders) AS o WHERE total > {{limit}} "
                    . "AND customer_id IN (SELECT id FROM customers WHERE city = '{{city}}')",
                'wrong' => 'SELECT id FROM',
                // Two broken rules, 20 % and 10 %.
                'mark' => 0.7,
                'seeds' => [self::SHOP, "INSERT INTO orders VALUES (9, 4, 500, 'paid');"],
                'rules' => [['forbid', 'SELECT *', 0, 0.2, 'Name the columns when n < 30 & "all" are not needed.'],
                    ['require', 'JOIN', 0, 0.1, '']],
            ],
            'SQL 4: change data' => [
                'mode' => 'sql_dml',
                'text' => 'Set all open orders to paid and delete customers without orders.',
                'right' => "UPDATE orders SET status = 'paid' WHERE status = 'open';\n"
                    . 'DELETE FROM customers WHERE id NOT IN (SELECT customer_id FROM orders);',
                'partly' => "UPDATE orders SET status = 'paid' WHERE status = 'open';",
                'wrong' => "UPDATE orders status = 'paid'",
                // One of the two changed tables is right.
                'mark' => 0.5,
                'seeds' => [self::SHOP],
            ],
            'SQL 5: schema and index' => [
                'mode' => 'sql_dml',
                'text' => 'Add an index so that orders of a customer are found without a scan.',
                'right' => 'CREATE INDEX idx_customer ON orders (customer_id);',
                'partly' => 'CREATE INDEX idx_status ON orders (status);',
                'wrong' => 'ATTACH DATABASE \'/tmp/x\' AS x;',
                'mark' => 0.0,
                'seeds' => [self::SHOP],
                'rules' => [['planrequire', 'USING INDEX', 0, 0.5, '']],
                'set' => ['planprobe' => 'SELECT * FROM orders WHERE customer_id = 1'],
            ],
            'SQL 6: the teacher decides' => [
                'mode' => 'sql_query',
                'text' => 'Count the customers per city.',
                'right' => 'SELECT city, COUNT(*) AS n FROM customers GROUP BY city',
                'partly' => 'SELECT city FROM customers GROUP BY city',
                'wrong' => 'SELECT 1',
                'mark' => null,
                'seeds' => [self::SHOP],
                'set' => ['gradingmethod' => 'rubric_hybrid'],
            ],
            'SQL 7: recursive query' => [
                'mode' => 'sql_query',
                'text' => 'Produce the numbers 1 to 10.',
                'right' => 'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 10) SELECT i FROM n',
                // Nine of nineteen rows in pairs: 2 * 9 / 19.
                'partly' => 'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 9) SELECT i FROM n',
                'wrong' => 'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n) SELECT COUNT(*) FROM n',
                'mark' => 18 / 19,
                'seeds' => [''],
                'set' => ['allowrecursive' => 1],
            ],
            'Terminal 1: search a log' => [
                'mode' => 'cli_read',
                'text' => 'Print the addresses that got a 403, one per line, sorted.',
                'right' => "grep ' 403\$' access.log | awk '{print \$1}' | sort -u",
                'partly' => "awk '{print \$1}' access.log | sort -u",
                'wrong' => 'cat /etc/shadow',
                // Two of the three printed lines are wanted: 2 * 2 / 5 in the first dataset, 2 * 3 / 7 in the second.
                'mark' => (4 / 5 + 6 / 7) / 2,
                'seeds' => [$home(), $home(', {"path": "/home/student/access.log", "content": "'
                    . '10.0.0.1 GET /index 200\\n10.0.0.2 GET /admin 403\\n10.0.0.4 GET /x 403\\n10.0.0.5 GET /y 403\\n"}')],
            ],
            'Terminal 2: report a value' => [
                'mode' => 'cli_read',
                'text' => 'Which path answered with status 500? Write only the path.',
                'right' => "awk '\$4 == 500 {print \$3}' access.log",
                'rightvalue' => '/login',
                'partly' => '/log',
                'wrong' => 'p<0.05 & "none"',
                'mark' => 0.0,
                'seeds' => [$home()],
                'set' => ['cliresponse' => 'value'],
            ],
            'Terminal 3: repair a server' => [
                'mode' => 'cli_mutate',
                'text' => 'Set the port in app.conf to 8080 and protect the key with 600.',
                'right' => "sed -i 's/port=80\$/port=8080/' app.conf\nchmod 600 key.pem",
                'partly' => "sed -i 's/port=80\$/port=8080/' app.conf",
                'wrong' => 'rm -rf /',
                'mark' => 0.5,
                'seeds' => ['{"files": [{"path": "/home/student/app.conf", "content": "name=A & B\\nport=80\\n"}, '
                    . '{"path": "/home/student/key.pem", "content": "secret", "mode": "0644"}]}'],
                'rules' => [['forbid', 'rm', 0, 0.5, 'Do not delete anything.']],
            ],
            'Terminal 4: checks for files' => [
                'mode' => 'cli_mutate',
                'text' => 'Create the folder backup and copy the log into it.',
                'right' => "mkdir backup\ncp access.log backup/",
                'partly' => 'mkdir backup',
                'wrong' => 'while true; do :; done',
                // One of two checks.
                'mark' => 0.5,
                'seeds' => [$home()],
                'checks' => "dir /home/student/backup\ncontent /home/student/backup/access.log",
            ],
            'Terminal 5: any order' => [
                'mode' => 'cli_read',
                'text' => 'List the request methods, in any order.',
                'right' => "cut -d' ' -f2 access.log | sort -u",
                'partly' => 'echo GET',
                'wrong' => ':(){ :|:& };:',
                // One line of three in pairs: 2 * 1 / 3.
                'mark' => 2 / 3,
                'seeds' => [$home()],
                'set' => ['stdoutmode' => 'set'],
            ],
        ];
    }

    /**
     * Form data of one question.
     *
     * @param string $name
     * @param array $question
     * @return stdClass
     */
    private function form(string $name, array $question): stdClass {
        $text = fn(string $value): array => ['text' => $value, 'format' => FORMAT_HTML];
        $form = (object)(($question['set'] ?? []) + [
            'name' => $name,
            'questiontext' => $text('<p>' . s($question['text']) . '</p>'),
            'generalfeedback' => $text('<p>See chapter "A &amp; B".</p>'),
            'defaultmark' => 1,
            'penalty' => 0.25,
            'sandboxmode' => $question['mode'],
            'gradingmethod' => 'weighted_partial',
            'referencesolution' => $question['right'],
            'variables' => $question['variables'] ?? '',
            'requirements' => "Read the task\nTest your answer with n < 30 rows & more",
            'correctfeedback' => $text('Right.'),
            'partiallycorrectfeedback' => $text('Partly right.'),
            'incorrectfeedback' => $text('Not right.'),
            'shownumcorrect' => 1,
            'hint' => [$text('First hint: p&lt;0.05'), $text('Second hint')],
            'hintshownumcorrect' => [1, 1],
        ]);
        foreach ($question['seeds'] as $i => $seed) {
            $form->datasetname[$i] = $i ? 'Hidden "' . $i . '" & more' : 'Your data';
            $form->datasetseed[$i] = $seed;
            $form->datasetextends[$i] = $question['mode'] === 'cli_read' ? 0 : 1;
            $form->datasetassertions[$i] = $question['checks'] ?? '';
            $form->datasethint[$i] = $question['hints'][$i] ?? '';
            $form->datasetweight[$i] = 1;
        }
        foreach ($question['rules'] ?? [] as $i => $rule) {
            [$form->ruletype[$i], $form->rulepattern[$i], $form->ruleisregex[$i], $form->rulepenalty[$i],
                $form->rulefeedback[$i]] = $rule;
        }
        return $form;
    }
}
