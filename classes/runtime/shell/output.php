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
 * Collects the output of several commands in order and enforces the output limit.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class output {
    /** @var array Chunks as [descriptor, text], where neighbours have different descriptors. */
    public array $chunks = [];

    /** @var int Bytes collected. */
    private int $size = 0;

    /**
     * Append chunks.
     *
     * @param array $chunks List of [descriptor, text].
     * @return void
     * @throws limit_error When there is too much output.
     */
    public function add(array $chunks): void {
        foreach ($chunks as [$fd, $text]) {
            if ($text === '') {
                continue;
            }
            $this->size += strlen($text);
            if ($this->size > interpreter::MAX_OUTPUT) {
                throw new limit_error('output limit reached');
            }
            $last = count($this->chunks) - 1;
            if ($last >= 0 && $this->chunks[$last][0] === $fd) {
                $this->chunks[$last][1] .= $text;
            } else {
                $this->chunks[] = [$fd, $text];
            }
        }
    }
}
