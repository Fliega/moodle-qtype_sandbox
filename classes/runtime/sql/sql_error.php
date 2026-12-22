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
 * Raised when an SQL run cannot continue. Carries machine-readable codes, because the worker process has no language strings.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sql_error extends \RuntimeException {
    /** @var string[] SQLite messages that mean a size limit was reached. */
    private const LIMIT_MESSAGES = ['database or disk is full', 'out of memory', 'string or blob too big'];

    /**
     * Create an error.
     *
     * @param string $status One of the sqlite_runner::STATUS_* constants.
     * @param string $reason Reason code, see executor::describe().
     * @param string $detail SQLite message, statement keyword or function name.
     */
    public function __construct(
        /** @var string Status of the run. */
        public readonly string $status,
        /** @var string Reason code. */
        public readonly string $reason,
        /** @var string Untranslated detail. */
        public readonly string $detail = ''
    ) {
        parent::__construct($reason . ($detail === '' ? '' : ': ' . $detail));
    }

    /**
     * Error for a message reported by SQLite.
     *
     * @param string $message
     * @return self
     */
    public static function from_sqlite(string $message): self {
        foreach (self::LIMIT_MESSAGES as $text) {
            if (stripos($message, $text) === 0) {
                return new self(sqlite_runner::STATUS_LIMIT, 'toolarge', $message);
            }
        }
        return new self(sqlite_runner::STATUS_ERROR, 'sqlite', $message);
    }
}
