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

/**
 * Regular expressions written by question authors, without delimiters.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pattern {
    /**
     * Whether a regular expression is valid.
     *
     * @param string $regex
     * @return bool
     */
    public static function is_valid(string $regex): bool {
        return @preg_match(self::delimit($regex) . 'u', '') !== false;
    }

    /**
     * Whether a regular expression matches a text.
     *
     * @param string $regex
     * @param string $text
     * @param string $flags PCRE modifiers.
     * @return bool|null Null when the expression is not valid or gives up on this text.
     */
    public static function matches(string $regex, string $text, string $flags = ''): ?bool {
        // Output of an answer is not always valid UTF-8.
        $unicode = preg_match('//u', $text) ? 'u' : '';
        $found = @preg_match(self::delimit($regex) . $flags . $unicode, $text);
        return $found === false ? null : $found === 1;
    }

    /**
     * Add delimiters. A slash that the author already escaped stays escaped once.
     *
     * @param string $regex
     * @return string
     */
    private static function delimit(string $regex): string {
        return '/' . preg_replace('~\\\\.(*SKIP)(*FAIL)|/~s', '\\/', $regex) . '/';
    }
}
