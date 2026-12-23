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

namespace qtype_sandbox\local;

use qtype_sandbox\runtime\sql\worker_process;

/**
 * Readiness checks of the server and the bundled assets, shown on the settings page.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class environment {
    /** @var string Status of a check that passed. */
    public const OK = 'ok';

    /** @var string Status of a check that limits some features. */
    public const WARNING = 'warning';

    /** @var string Status of a check that blocks a mode. */
    public const ERROR = 'error';

    /**
     * Which SQLite driver the server-side grader can use.
     *
     * @return string|null 'sqlite3', 'pdo_sqlite' or null.
     */
    public static function sqlite_driver(): ?string {
        if (class_exists(\SQLite3::class)) {
            return 'sqlite3';
        }
        if (class_exists(\PDO::class) && in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            return 'pdo_sqlite';
        }
        return null;
    }

    /**
     * Version of the SQLite library the server uses, or null.
     *
     * @return string|null
     */
    public static function sqlite_version(): ?string {
        if (class_exists(\SQLite3::class)) {
            return \SQLite3::version()['versionString'] ?? null;
        }
        if (self::sqlite_driver() === 'pdo_sqlite') {
            $pdo = new \PDO('sqlite::memory:');
            return (string)$pdo->query('select sqlite_version()')->fetchColumn();
        }
        return null;
    }

    /**
     * Whether grading can run SQL in a separate PHP process with a hard time limit.
     *
     * @return bool
     */
    public static function can_isolate(): bool {
        global $CFG;

        $needed = ['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'];
        $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
        return !array_diff($needed, array_filter($needed, 'function_exists')) && !array_intersect($needed, $disabled)
            && !empty($CFG->pathtophp) && is_executable($CFG->pathtophp);
    }

    /**
     * How SQL grading runs on this site. This starts the separate process once to see whether it works.
     *
     * @return array ['label' => string, 'status' => string, 'detail' => string]
     */
    public static function check_isolation(): array {
        global $CFG;

        if (get_config('qtype_sandbox', 'isolation') === 'inprocess') {
            [$status, $detail] = [self::WARNING, 'checkisolationinprocess'];
        } else if (self::can_isolate() && worker_process::run($CFG->pathtophp, [], 1, 1) !== null) {
            [$status, $detail] = [self::OK, 'checkisolationok'];
        } else {
            [$status, $detail] = [self::ERROR, 'checkisolationmissing'];
        }
        return ['label' => get_string('checkisolation', 'qtype_sandbox'), 'status' => $status,
            'detail' => get_string($detail, 'qtype_sandbox')];
    }

    /**
     * Whether the browser SQLite engine is bundled with the plugin.
     *
     * @return bool
     */
    public static function has_browser_sqlite(): bool {
        $dir = \core_component::get_plugin_directory('qtype', 'sandbox') . '/thirdparty/sqljs';
        return is_readable($dir . '/sql-wasm.js') && is_readable($dir . '/sql-wasm.wasm');
    }

    /**
     * All readiness checks.
     *
     * @return array List of ['label' => string, 'status' => string, 'detail' => string].
     */
    public static function checks(): array {
        $checks = [];
        $driver = self::sqlite_driver();
        $checks[] = [
            'label' => get_string('checksqlite', 'qtype_sandbox'),
            'status' => $driver ? self::OK : self::ERROR,
            'detail' => $driver ? get_string('checksqliteok', 'qtype_sandbox', (object)['driver' => $driver,
                'version' => self::sqlite_version()]) : get_string('checksqlitemissing', 'qtype_sandbox'),
        ];
        $checks[] = self::check_isolation();
        $assets = self::has_browser_sqlite();
        $checks[] = [
            'label' => get_string('checkassets', 'qtype_sandbox'),
            'status' => $assets ? self::OK : self::WARNING,
            'detail' => get_string($assets ? 'checkassetsok' : 'checkassetsmissing', 'qtype_sandbox'),
        ];
        return $checks;
    }
}
