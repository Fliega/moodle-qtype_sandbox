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
 * Standard input of a command, consumed as it is read.
 *
 * Commands in a group or loop share one input, so "while read line" advances and a second reader sees only the rest.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class input {
    /** @var int Offset of the first unread byte. */
    private int $pos = 0;

    /**
     * Create an input.
     *
     * @param string $data
     */
    public function __construct(
        /** @var string The whole input. */
        private readonly string $data
    ) {
    }

    /**
     * Read everything that is left.
     *
     * @return string
     */
    public function read_all(): string {
        $rest = substr($this->data, $this->pos);
        $this->pos = strlen($this->data);
        return $rest;
    }

    /**
     * Read one line.
     *
     * @return array [line without its newline, whether it was terminated by a newline]
     */
    public function read_line(): array {
        $end = strpos($this->data, "\n", $this->pos);
        if ($end === false) {
            return [$this->read_all(), false];
        }
        $line = substr($this->data, $this->pos, $end - $this->pos);
        $this->pos = $end + 1;
        return [$line, true];
    }
}
