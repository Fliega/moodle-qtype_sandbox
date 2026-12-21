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

namespace qtype_sandbox;

use qtype_sandbox\runtime\shell\arithmetic;
use qtype_sandbox\runtime\shell\awk;
use qtype_sandbox\runtime\shell\awk_functions;
use qtype_sandbox\runtime\shell\awk_lexer;
use qtype_sandbox\runtime\shell\awk_parser;
use qtype_sandbox\runtime\shell\awk_reader;
use qtype_sandbox\runtime\shell\awk_strnum;
use qtype_sandbox\runtime\shell\command;
use qtype_sandbox\runtime\shell\diff;
use qtype_sandbox\runtime\shell\file_utilities;
use qtype_sandbox\runtime\shell\filesystem;
use qtype_sandbox\runtime\shell\find;
use qtype_sandbox\runtime\shell\format;
use qtype_sandbox\runtime\shell\grep;
use qtype_sandbox\runtime\shell\input;
use qtype_sandbox\runtime\shell\interpreter;
use qtype_sandbox\runtime\shell\jq;
use qtype_sandbox\runtime\shell\jq_json;
use qtype_sandbox\runtime\shell\jq_parser;
use qtype_sandbox\runtime\shell\jq_values;
use qtype_sandbox\runtime\shell\output;
use qtype_sandbox\runtime\shell\parser;
use qtype_sandbox\runtime\shell\regex;
use qtype_sandbox\runtime\shell\sed;
use qtype_sandbox\runtime\shell\sed_parser;
use qtype_sandbox\runtime\shell\sort;
use qtype_sandbox\runtime\shell\text_utilities;
use qtype_sandbox\runtime\shell\utilities;

#[\PHPUnit\Framework\Attributes\CoversClass(arithmetic::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(awk::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(awk_functions::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(awk_lexer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(awk_parser::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(awk_reader::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(awk_strnum::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(command::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(diff::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(file_utilities::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(filesystem::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(find::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(format::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(grep::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(input::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(interpreter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(jq::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(jq_json::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(jq_parser::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(jq_values::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(output::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(parser::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(regex::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(sed::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(sed_parser::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(sort::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(text_utilities::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(utilities::class)]
/**
 * Compares the emulated shell with output recorded from bash, the GNU tools and jq.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\runtime\shell\arithmetic
 * @covers     \qtype_sandbox\runtime\shell\awk
 * @covers     \qtype_sandbox\runtime\shell\awk_functions
 * @covers     \qtype_sandbox\runtime\shell\awk_lexer
 * @covers     \qtype_sandbox\runtime\shell\awk_parser
 * @covers     \qtype_sandbox\runtime\shell\awk_reader
 * @covers     \qtype_sandbox\runtime\shell\awk_strnum
 * @covers     \qtype_sandbox\runtime\shell\command
 * @covers     \qtype_sandbox\runtime\shell\diff
 * @covers     \qtype_sandbox\runtime\shell\file_utilities
 * @covers     \qtype_sandbox\runtime\shell\filesystem
 * @covers     \qtype_sandbox\runtime\shell\find
 * @covers     \qtype_sandbox\runtime\shell\format
 * @covers     \qtype_sandbox\runtime\shell\grep
 * @covers     \qtype_sandbox\runtime\shell\input
 * @covers     \qtype_sandbox\runtime\shell\interpreter
 * @covers     \qtype_sandbox\runtime\shell\jq
 * @covers     \qtype_sandbox\runtime\shell\jq_json
 * @covers     \qtype_sandbox\runtime\shell\jq_parser
 * @covers     \qtype_sandbox\runtime\shell\jq_values
 * @covers     \qtype_sandbox\runtime\shell\output
 * @covers     \qtype_sandbox\runtime\shell\parser
 * @covers     \qtype_sandbox\runtime\shell\regex
 * @covers     \qtype_sandbox\runtime\shell\sed
 * @covers     \qtype_sandbox\runtime\shell\sed_parser
 * @covers     \qtype_sandbox\runtime\shell\sort
 * @covers     \qtype_sandbox\runtime\shell\text_utilities
 * @covers     \qtype_sandbox\runtime\shell\utilities
 */
final class shell_conformance_test extends \basic_testcase {
    /** @var array Decoded fixture. */
    private static array $fixture = [];

    /**
     * The recorded commands. The JavaScript shell is checked against the same file.
     *
     * @return array
     */
    private static function fixture(): array {
        if (!self::$fixture) {
            $json = file_get_contents(__DIR__ . '/fixtures/shell_conformance.json');
            self::$fixture = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        }
        return self::$fixture;
    }

    /**
     * Every recorded command.
     *
     * @return array
     */
    public static function command_provider(): array {
        $cases = [];
        foreach (self::fixture()['cases'] as $i => $case) {
            $cases['#' . $i . ' ' . $case['command']] = [$case['command'], $case['stdout'], $case['exit']];
        }
        return $cases;
    }

    /**
     * Output and exit status are the same as those of the real tools.
     *
     * @dataProvider command_provider
     * @param string $command
     * @param string $stdout
     * @param int $exit
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('command_provider')]
    public function test_command(string $command, string $stdout, int $exit): void {
        $result = (new interpreter(filesystem::from_seed(self::fixture()['seed']), 10.0))->run($command);
        $this->assertSame($stdout, $result['stdout']);
        $this->assertSame($exit, $result['exit'], $result['stderr']);
    }
}
