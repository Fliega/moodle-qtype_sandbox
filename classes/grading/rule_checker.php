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

declare(strict_types=1);

namespace qtype_sandbox\grading;

use qtype_sandbox\local\config;
use qtype_sandbox\local\pattern;
use qtype_sandbox\runtime\sql\sql_error;
use qtype_sandbox\runtime\sql\statement_splitter;

/**
 * Checks the structural rules of a question: constructs an answer must or must not use, and its query plan.
 *
 * Keywords and phrases are compared token by token, so comments and strings never count and white space does not matter.
 * Regular expressions see the code without comments.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class rule_checker {
    /** @var array<string, string> Operators with the same meaning. */
    private const SAME_OPERATORS = ['<>' => '!=', '==' => '='];

    /** @var string[] Reserved words; between quotes they are names and never the construct. */
    private const RESERVED = ['SELECT', 'FROM', 'WHERE', 'JOIN', 'ON', 'USING', 'GROUP', 'ORDER', 'HAVING', 'LIMIT', 'DISTINCT',
        'UNION', 'INTERSECT', 'EXCEPT', 'ALL', 'AND', 'OR', 'NOT', 'NULL', 'IS', 'IN', 'EXISTS', 'BETWEEN', 'CASE', 'WHEN',
        'THEN', 'ELSE', 'CREATE', 'TABLE', 'INDEX', 'INSERT', 'INTO', 'VALUES', 'UPDATE', 'SET', 'DELETE', 'DROP', 'ALTER',
        'ADD', 'AS', 'UNIQUE', 'PRIMARY', 'FOREIGN', 'REFERENCES', 'CONSTRAINT', 'CHECK', 'DEFAULT', 'TO', 'TRANSACTION'];

    /** @var array SQL tokens of the answer as [type, text]. */
    private array $tokens = [];

    /** @var string The answer without comments. */
    private string $code;

    /** @var shell_inspector|null Structure of a shell answer. */
    private ?shell_inspector $shell = null;

    /**
     * Read an answer.
     *
     * @param string $mode Sandbox mode.
     * @param string $answer
     * @param string[] $plan Query plan on the visible dataset.
     */
    public function __construct(
        /** @var string Sandbox mode. */
        private readonly string $mode,
        string $answer,
        /** @var string[] Query plan on the visible dataset. */
        private readonly array $plan
    ) {
        if (config::is_sql($mode)) {
            try {
                $this->code = statement_splitter::without_comments($answer);
                $this->tokens = self::tokens($answer);
            } catch (sql_error $e) {
                $this->code = '';
            }
        } else {
            $this->code = preg_replace('/^[ \t]*#.*$/m', '', $answer);
            $this->shell = new shell_inspector($answer);
        }
    }

    /**
     * Check rules.
     *
     * @param object[] $rules Rules of a question instance.
     * @return array One entry per rule: ruletype, pattern, penalty, violated and feedback.
     */
    public function check(array $rules): array {
        return array_map(function (object $rule): array {
            $found = str_starts_with($rule->ruletype, 'plan') ? $this->is_in_plan($rule) : $this->is_in_code($rule);
            $required = in_array($rule->ruletype, ['require', 'planrequire'], true);
            return [
                'ruletype' => $rule->ruletype,
                'pattern' => $rule->pattern,
                'penalty' => $rule->penalty,
                // A rule that cannot be decided is a mistake of the author and never costs marks.
                'violated' => $found !== null && $found !== $required,
                'feedback' => $rule->feedback,
            ];
        }, array_values($rules));
    }

    /**
     * Whether the answer contains the pattern of a rule.
     *
     * @param object $rule
     * @return bool|null Null when it cannot be decided.
     */
    private function is_in_code(object $rule): ?bool {
        if ($rule->isregex) {
            return pattern::matches($rule->pattern, $this->code, $this->shell ? 'm' : 'im');
        }
        if ($this->shell) {
            return $this->shell->contains($rule->pattern);
        }
        try {
            $wanted = self::tokens($rule->pattern);
        } catch (sql_error $e) {
            return null;
        }
        if (!$wanted) {
            return null;
        }
        for ($start = 0; $start + count($wanted) <= count($this->tokens); $start++) {
            if ($this->is_at($wanted, $start, $rule->ruletype === 'forbid')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the answer has the wanted tokens at a position.
     *
     * @param array $wanted
     * @param int $start
     * @param bool $quoted Whether quoted names count, so that quotes do not hide a forbidden function or table.
     * @return bool
     */
    private function is_at(array $wanted, int $start, bool $quoted): bool {
        foreach ($wanted as $i => [$type, $text]) {
            [$foundtype, $foundtext] = $this->tokens[$start + $i];
            $sametype = $type === $foundtype || ($quoted && $type === 'word' && $foundtype === 'quoted'
                && !in_array($text, self::RESERVED, true));
            if (!$sametype || $text !== $foundtext) {
                return false;
            }
        }
        return true;
    }

    /**
     * Tokens in a form that can be compared.
     *
     * @param string $sql
     * @return array
     * @throws sql_error
     */
    private static function tokens(string $sql): array {
        return array_map(fn(array $token): array => [$token[0], match ($token[0]) {
            'word' => strtoupper($token[1]),
            'quoted' => strtoupper(substr($token[1], 1, -1)),
            'operator' => self::SAME_OPERATORS[$token[1]] ?? $token[1],
            default => $token[1],
        }], statement_splitter::tokens($sql));
    }

    /**
     * Whether a step of the query plan contains the pattern of a rule.
     *
     * @param object $rule
     * @return bool|null Null when it cannot be decided.
     */
    private function is_in_plan(object $rule): ?bool {
        if (!config::is_sql($this->mode)) {
            return null;
        }
        $found = false;
        foreach ($this->plan as $step) {
            if ($rule->isregex) {
                $found = pattern::matches($rule->pattern, $step, 'i');
            } else {
                // A covering index is an index too, although SQLite puts a word between USING and INDEX.
                $text = self::normalise_plan($step);
                $wanted = self::normalise_plan($rule->pattern);
                $found = str_contains($text, $wanted) || str_contains(str_replace('COVERING ', '', $text), $wanted);
            }
            if ($found !== false) {
                return $found;
            }
        }
        return $found;
    }

    /**
     * Text of a plan step without the differences between SQLite versions: before 3.36 it said "SCAN TABLE name".
     *
     * @param string $text
     * @return string
     */
    private static function normalise_plan(string $text): string {
        $text = strtoupper(trim(preg_replace('/\s+/', ' ', $text)));
        return preg_replace('/\b(SCAN|SEARCH) TABLE\b/', '$1', $text);
    }
}
