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

namespace qtype_sandbox\runtime\shell;

/**
 * Registry of the emulated utilities and the classes that implement them.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class utilities {
    /** @var array<string, string> Command names and the methods that implement them. */
    private const COMMANDS = [
        'awk' => 'awk::run',
        'basename' => 'file_utilities::basename',
        'cat' => 'text_utilities::cat',
        'chgrp' => 'file_utilities::chgrp',
        'chmod' => 'file_utilities::chmod',
        'chown' => 'file_utilities::chown',
        'cp' => 'file_utilities::cp',
        'cut' => 'text_utilities::cut',
        'diff' => 'diff::run',
        'dirname' => 'file_utilities::dirname',
        'egrep' => 'grep::run',
        'fgrep' => 'grep::run',
        'find' => 'find::run',
        'grep' => 'grep::run',
        'head' => 'text_utilities::head',
        'jq' => 'jq::run',
        'ls' => 'file_utilities::ls',
        'mkdir' => 'file_utilities::mkdir',
        'mv' => 'file_utilities::mv',
        'nl' => 'text_utilities::nl',
        'paste' => 'text_utilities::paste',
        'rev' => 'text_utilities::rev',
        'rm' => 'file_utilities::rm',
        'rmdir' => 'file_utilities::rmdir',
        'sed' => 'sed::run',
        'seq' => 'text_utilities::seq',
        'sort' => 'sort::run',
        'stat' => 'file_utilities::stat',
        'tac' => 'text_utilities::tac',
        'tail' => 'text_utilities::tail',
        'tee' => 'file_utilities::tee',
        'touch' => 'file_utilities::touch',
        'tr' => 'text_utilities::tr',
        'uniq' => 'text_utilities::uniq',
        'wc' => 'text_utilities::wc',
        'xargs' => 'text_utilities::xargs',
    ];

    /**
     * Whether a utility exists.
     *
     * @param string $name
     * @return bool
     */
    public static function has(string $name): bool {
        return isset(self::COMMANDS[$name]);
    }

    /**
     * Names of all utilities.
     *
     * @return string[]
     */
    public static function names(): array {
        return array_keys(self::COMMANDS);
    }

    /**
     * Run a utility; output and exit status are left in the command.
     *
     * @param command $command
     * @return void
     * @throws shell_error
     */
    public static function run(command $command): void {
        [$class, $method] = explode('::', self::COMMANDS[$command->name]);
        $class = __NAMESPACE__ . '\\' . $class;
        $class::$method($command);
    }
}
