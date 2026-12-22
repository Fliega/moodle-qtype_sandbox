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

namespace qtype_sandbox\runtime\sql;

/**
 * Decides which SQL a run may execute.
 *
 * The first keyword of every statement is checked before SQLite sees it. With the sqlite3 driver the same policy is
 * also applied by SQLite's authorizer, which sees through views, triggers and common table expressions.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sql_guard {
    /** @var string[] Statements that only read. */
    private const READ = ['SELECT', 'WITH', 'VALUES'];

    /** @var string[] Statements that change data, schema or transaction state. */
    private const WRITE = ['INSERT', 'REPLACE', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'BEGIN', 'COMMIT', 'END',
        'ROLLBACK', 'SAVEPOINT', 'RELEASE', 'REINDEX', 'ANALYZE'];

    /** @var string[] Statements that reach files or change the engine. */
    private const FORBIDDEN = ['ATTACH', 'DETACH', 'VACUUM', 'PRAGMA'];

    /** @var string[] Statements whose query plan SQLite can explain. */
    private const EXPLAINABLE = ['SELECT', 'WITH', 'VALUES', 'INSERT', 'REPLACE', 'UPDATE', 'DELETE'];

    /** @var string[] Pragmas that only read the schema, for verification queries. */
    private const READ_PRAGMAS = ['table_info', 'table_xinfo', 'table_list', 'index_list', 'index_info', 'index_xinfo',
        'foreign_key_list', 'foreign_key_check'];

    /** @var string[] Pragmas that seeds may use; database dumps contain some of them. */
    private const SEED_PRAGMAS = ['foreign_keys', 'defer_foreign_keys', 'recursive_triggers', 'case_sensitive_like',
        'user_version', 'application_id', 'encoding'];

    /** @var string[] Functions that load code or allocate any amount of memory in one call. */
    private const FORBIDDEN_FUNCTIONS = ['load_extension', 'randomblob', 'zeroblob', 'fts3_tokenizer'];

    /** @var int[] Authorizer actions that are part of reading: read a column and select. */
    private const READ_ACTIONS = [20, 21];

    /** @var int Authorizer action code of a pragma. */
    private const ACTION_PRAGMA = 19;

    /** @var int Authorizer action code of an update. */
    private const ACTION_UPDATE = 23;

    /** @var int Authorizer action code of a function call. */
    private const ACTION_FUNCTION = 31;

    /** @var int Authorizer action code of a recursive common table expression. */
    private const ACTION_RECURSIVE = 33;

    /** @var array<int, string> Authorizer actions that are never allowed. */
    private const FORBIDDEN_ACTIONS = [24 => 'ATTACH', 25 => 'DETACH', 29 => 'CREATE VIRTUAL TABLE', 30 => 'DROP VIRTUAL TABLE'];

    /** @var sql_error|null The last action the authorizer refused. */
    private ?sql_error $denied = null;

    /**
     * Create a policy.
     *
     * @param bool $readonly Whether data and schema must stay unchanged.
     * @param bool $trusted Whether the SQL was written by the author of the question.
     * @param bool $recursive Whether recursive common table expressions are allowed.
     */
    public function __construct(
        /** @var bool Whether data and schema must stay unchanged. */
        public readonly bool $readonly,
        /** @var bool Whether the SQL was written by the author of the question. */
        private readonly bool $trusted,
        /** @var bool Whether recursive common table expressions are allowed. */
        public readonly bool $recursive
    ) {
    }

    /**
     * Policy for seed scripts.
     *
     * @return self
     */
    public static function for_seed(): self {
        return new self(false, true, true);
    }

    /**
     * Policy for the verification queries of the author.
     *
     * @return self
     */
    public static function for_check(): self {
        return new self(true, true, true);
    }

    /**
     * Check a statement before it is prepared.
     *
     * @param array $statement Element of statement_splitter::split().
     * @return void
     * @throws sql_error When the statement is not allowed.
     */
    public function check(array $statement): void {
        $words = statement_splitter::without_explain($statement['words']);
        $first = $words[0] ?? '';
        if ($first === 'CREATE' && ($words[1] ?? '') === 'VIRTUAL') {
            throw self::blocked('statement', 'CREATE VIRTUAL TABLE');
        }
        if (in_array($first, self::FORBIDDEN, true)) {
            if ($first !== 'PRAGMA' || !$this->is_allowed_pragma($statement['sql'])) {
                throw self::blocked('statement', $first);
            }
            return;
        }
        if (in_array($first, self::READ, true)) {
            return;
        }
        if (!in_array($first, self::WRITE, true)) {
            // SQLite would report the same, but nothing unknown should reach it.
            $token = $first === '' ? (statement_splitter::tokens($statement['sql'])[0][1] ?? '') : $first;
            throw new sql_error(sqlite_runner::STATUS_ERROR, 'sqlite', 'near "' . $token . '": syntax error');
        }
        if ($this->readonly) {
            throw self::blocked('readonly', $first);
        }
    }

    /**
     * Check functions and pragma tables by name, for drivers without an authorizer.
     *
     * @param string $sql One statement.
     * @return void
     * @throws sql_error When the statement uses a forbidden name.
     */
    public function check_names(string $sql): void {
        foreach (statement_splitter::tokens($sql) as [$type, $text]) {
            if ($type !== 'word' && $type !== 'quoted') {
                continue;
            }
            $name = strtolower(trim($text, "\"\x60[]"));
            if (in_array($name, self::FORBIDDEN_FUNCTIONS, true)) {
                throw self::blocked('function', $name);
            }
            if (str_starts_with($name, 'pragma_') && !$this->is_allowed_pragma_name(substr($name, 7))) {
                throw self::blocked('statement', 'PRAGMA');
            }
        }
    }

    /**
     * Whether the query plan of a statement can be explained.
     *
     * @param array $statement Element of statement_splitter::split().
     * @return bool
     */
    public static function is_explainable(array $statement): bool {
        return in_array($statement['words'][0] ?? '', self::EXPLAINABLE, true);
    }

    /**
     * Authorizer callback of the sqlite3 driver.
     *
     * @param int $action
     * @param string|null $first First argument of the action, for example the pragma name.
     * @param string|null $second Second argument of the action, for example the function name.
     * @return bool
     */
    public function authorize(int $action, ?string $first, ?string $second): bool {
        $error = $this->find_violation($action, strtolower((string)$first), strtolower((string)$second));
        // The first refusal is the cause; SQLite may ask about more actions of the same statement.
        $this->denied ??= $error;
        return $error === null;
    }

    /**
     * Return and forget the last refusal of the authorizer.
     *
     * @return sql_error|null
     */
    public function take_denied(): ?sql_error {
        $denied = $this->denied;
        $this->denied = null;
        return $denied;
    }

    /**
     * Find out whether an authorizer action breaks the policy.
     *
     * @param int $action
     * @param string $first
     * @param string $second
     * @return sql_error|null
     */
    private function find_violation(int $action, string $first, string $second): ?sql_error {
        if (isset(self::FORBIDDEN_ACTIONS[$action])) {
            return self::blocked('statement', self::FORBIDDEN_ACTIONS[$action]);
        }
        return match ($action) {
            self::ACTION_PRAGMA => $this->is_allowed_pragma_name($first) ? null : self::blocked('statement', 'PRAGMA'),
            self::ACTION_FUNCTION => in_array($second, self::FORBIDDEN_FUNCTIONS, true) ? self::blocked('function', $second) : null,
            self::ACTION_RECURSIVE => $this->recursive ? null : self::blocked('recursive'),
            default => $this->readonly && !self::is_read_action($action, $first) ? self::blocked('readonly') : null,
        };
    }

    /**
     * Whether an authorizer action leaves data and schema unchanged.
     *
     * SQLite reports an update of sqlite_master when it opens a table function such as json_each. A real change of that table
     * needs the writable_schema pragma, which is never allowed.
     *
     * @param int $action
     * @param string $first
     * @return bool
     */
    private static function is_read_action(int $action, string $first): bool {
        return in_array($action, self::READ_ACTIONS, true) || ($action === self::ACTION_UPDATE && $first === 'sqlite_master');
    }

    /**
     * Whether a PRAGMA statement is allowed.
     *
     * @param string $sql
     * @return bool
     */
    private function is_allowed_pragma(string $sql): bool {
        $names = array_values(array_filter(
            statement_splitter::tokens($sql),
            fn(array $token): bool => $token[0] === 'word' && strcasecmp($token[1], 'main') !== 0
        ));
        return strcasecmp($names[0][1] ?? '', 'PRAGMA') === 0 && $this->is_allowed_pragma_name(strtolower($names[1][1] ?? ''));
    }

    /**
     * Whether a pragma is allowed.
     *
     * @param string $name Name in lower case.
     * @return bool
     */
    private function is_allowed_pragma_name(string $name): bool {
        return $this->trusted && (in_array($name, self::READ_PRAGMAS, true)
            || (!$this->readonly && in_array($name, self::SEED_PRAGMAS, true)));
    }

    /**
     * Error for SQL that is not allowed.
     *
     * @param string $reason
     * @param string $detail
     * @return sql_error
     */
    private static function blocked(string $reason, string $detail = ''): sql_error {
        return new sql_error(sqlite_runner::STATUS_BLOCKED, $reason, $detail);
    }
}
