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
 * Splits a text into awk records.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class awk_reader {
    /** @var int Offset of the next record. */
    private int $pos = 0;

    /**
     * Create a reader.
     *
     * @param string $text
     */
    public function __construct(
        /** @var string The text to split. */
        private readonly string $text
    ) {
    }

    /**
     * Read the next record.
     *
     * @param string $rs Record separator: one character, empty for paragraphs, or a regular expression.
     * @return string|null Null at the end.
     */
    public function next(string $rs): ?string {
        if ($rs === '') {
            $this->pos += strspn($this->text, "\n", $this->pos);
        }
        if ($this->pos >= strlen($this->text)) {
            return null;
        }
        if (strlen($rs) > 1) {
            $m = (new regex($rs, regex::EXTENDED | regex::AWKCLASS))->exec($this->text, $this->pos);
            [$end, $length] = $m === null || $m[1] === 0 ? [false, 0] : $m;
        } else {
            $separator = $rs === '' ? "\n\n" : $rs;
            $end = strpos($this->text, $separator, $this->pos);
            $length = strlen($separator);
        }
        if ($end === false) {
            $record = substr($this->text, $this->pos);
            $this->pos = strlen($this->text);
            // The newline that ends the text belongs to the last paragraph or regex-separated record.
            return $rs === '' ? rtrim($record, "\n") : $record;
        }
        $record = substr($this->text, $this->pos, $end - $this->pos);
        $this->pos = $end + $length;
        return $record;
    }
}
