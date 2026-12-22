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
 * Text from the input that looks like a number.
 *
 * awk compares such values as numbers but prints them exactly as they were read.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class awk_strnum implements \Stringable {
    /**
     * Create a value.
     *
     * @param string $text
     * @param float $number
     */
    private function __construct(
        /** @var string The original text. */
        public readonly string $text,
        /** @var float Its numeric value. */
        public readonly float $number
    ) {
    }

    /**
     * The original text.
     *
     * @return string
     */
    public function __toString(): string {
        return $this->text;
    }

    /**
     * Wrap input text if it looks numeric.
     *
     * @param string $text
     * @return self|string
     */
    public static function wrap(string $text): self|string {
        if (preg_match('/^[ \t\r\n]*[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?[ \t\r\n]*$/D', $text)) {
            return new self($text, (float)trim($text));
        }
        return $text;
    }
}
