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
use qtype_sandbox\runtime\shell\expansion_error;
use qtype_sandbox\runtime\shell\filesystem;
use qtype_sandbox\runtime\shell\interpreter;
use qtype_sandbox\runtime\shell\limit_error;
use qtype_sandbox\runtime\shell\output;
use qtype_sandbox\runtime\shell\parser;
use qtype_sandbox\runtime\shell\shell_error;

#[\PHPUnit\Framework\Attributes\CoversClass(interpreter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(arithmetic::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(parser::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(output::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(expansion_error::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(limit_error::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(shell_error::class)]
/**
 * Tests for the behaviour of the shell that recorded output does not cover: state, limits, errors and sudo.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\runtime\shell\interpreter
 * @covers     \qtype_sandbox\runtime\shell\arithmetic
 * @covers     \qtype_sandbox\runtime\shell\parser
 * @covers     \qtype_sandbox\runtime\shell\output
 * @covers     \qtype_sandbox\runtime\shell\expansion_error
 * @covers     \qtype_sandbox\runtime\shell\limit_error
 * @covers     \qtype_sandbox\runtime\shell\shell_error
 */
final class shell_interpreter_test extends \basic_testcase {
    /**
     * Create a shell on a small filesystem.
     *
     * @return interpreter
     */
    private function shell(): interpreter {
        return new interpreter(filesystem::from_seed(['files' => [
            ['path' => '/home/student/a.txt', 'content' => "one\ntwo\n"],
            ['path' => '/etc/secret', 'content' => "root only\n", 'mode' => '0600', 'owner' => 'root', 'group' => 'root'],
        ]]), 2.0);
    }

    /**
     * Variables, the working directory and the exit status last from one command line to the next.
     */
    public function test_state_is_kept_between_runs(): void {
        $shell = $this->shell();
        $shell->run('x=5; mkdir d; cd d');
        $result = $shell->run('echo $x; pwd; false');
        $this->assertSame("5\n/home/student/d\n", $result['stdout']);
        $this->assertSame('/home/student/d', $result['cwd']);
        $this->assertSame("1\n", $shell->run('echo $?')['stdout']);
    }

    /**
     * Standard output and errors stay in the order in which they were written.
     */
    public function test_output_is_interleaved(): void {
        $result = $this->shell()->run('echo a; ls nosuch; echo b');
        $error = "ls: cannot access 'nosuch': No such file or directory\n";
        $this->assertSame("a\n" . $error . "b\n", $result['output']);
        $this->assertSame("a\nb\n", $result['stdout']);
        $this->assertSame($error, $result['stderr']);
    }

    /**
     * Errors inside a command substitution are shown and do not end up in the value.
     */
    public function test_substitution_errors_are_shown(): void {
        $result = $this->shell()->run('x=$(cat nosuch); echo "[$x]"');
        $this->assertSame("[]\n", $result['stdout']);
        $this->assertSame("cat: nosuch: No such file or directory\n", $result['stderr']);
    }

    /**
     * Only sudo gives access to files of root, and only when it is allowed.
     */
    public function test_sudo(): void {
        $shell = $this->shell();
        $this->assertSame(1, $shell->run('cat /etc/secret')['exit']);
        $this->assertSame("student is not in the sudoers file.\n", $shell->run('sudo cat /etc/secret')['stderr']);
        $shell->sudo = true;
        $this->assertSame("root only\n", $shell->run('sudo cat /etc/secret')['stdout']);
        $this->assertSame("student\n", $shell->run('whoami')['stdout']);
        $this->assertSame(1, $shell->run('cat /etc/secret')['exit']);
    }

    /**
     * The clear command is reported to the terminal, once.
     */
    public function test_clear(): void {
        $shell = $this->shell();
        $this->assertTrue($shell->run('clear')['clear']);
        $this->assertFalse($shell->run('true')['clear']);
    }

    /**
     * The id command numbers root 0 and other names from 1000 on.
     */
    public function test_id(): void {
        $shell = $this->shell();
        $this->assertSame("uid=1000(student) gid=1000(student) groups=1000(student)\n", $shell->run('id')['stdout']);
        $this->assertSame("student\n1000\n", $shell->run('id -un; id -g')['stdout']);
        $this->assertSame(1, $shell->run('id -Z')['exit']);
    }

    /**
     * A syntax error stops the whole line before anything runs.
     */
    public function test_syntax_error(): void {
        $result = $this->shell()->run('echo a; if true; then echo b');
        $this->assertSame('', $result['stdout']);
        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('syntax error', $result['stderr']);
    }

    /**
     * Scripts that would run for too long or grow without end.
     *
     * @return array
     */
    public static function limit_provider(): array {
        return [
            'endless loop' => ['while true; do :; done'],
            'endless output' => ['while true; do cat a.txt a.txt > b; cat b b > a.txt; cat a.txt; done'],
            'growing variable' => ['x=aaaaaaaaaaaaaaaa; while true; do x=$x$x; done'],
            'brace expansion' => ['echo {1..1000}{1..1000}'],
            'wide printf' => ['printf %1000000000d 1'],
            'long sequence' => ['seq 1 1000000000'],
            'recursive script' => ["echo 'bash s.sh' > s.sh; bash s.sh"],
            'nested substitution' => ['echo ' . str_repeat('$(echo ', 60) . 'x' . str_repeat(')', 60)],
            'nested subshells' => [str_repeat('(', 500) . 'echo x' . str_repeat(')', 500)],
            'backtracking pattern' => ["echo aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa! | grep -E '^(a+)+\$'"],
            'awk loop' => ["awk 'BEGIN { while (1); }'"],
            'awk recursion' => ["awk 'function f() { f() } BEGIN { f() }'"],
            'awk array' => ["awk 'BEGIN { while (1) a[i++] = i }'"],
            'awk field' => ["awk 'BEGIN { \$100000000 = 1 }'"],
            'jq recursion' => ["jq -n 'def f: f; f'"],
            'jq array' => ["jq -n '[1] | until(false; . + .)'"],
            'jq string' => ["jq -n '\"x\" * 1000000000000'"],
            'sed loop' => ["sed ':a;G;h;ba' a.txt"],
        ];
    }

    /**
     * Every limit ends the run with status 124 and a message, close to the time limit at the latest.
     *
     * @dataProvider limit_provider
     * @param string $script
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('limit_provider')]
    public function test_limits(string $script): void {
        $start = microtime(true);
        $result = $this->shell()->run($script);
        $this->assertSame(124, $result['exit']);
        $this->assertStringStartsWith('sandbox: ', $result['stderr']);
        $this->assertLessThan(10, microtime(true) - $start);
    }

    /**
     * Programs whose single steps take very long or nest very deeply; the browser is tested with the same file.
     *
     * @return array
     */
    public static function long_step_provider(): array {
        $fixture = json_decode(file_get_contents(__DIR__ . '/fixtures/shell_limits.json'), true);
        return array_column(array_map(fn(array $case): array => [$case['name'], [$case['command']]], $fixture['limits']), 1, 0) + [
            'jq contains in strings' => ['jq -n \'("a" * 1000000) | contains("a" * 250000 + "b" + "a" * 250000)\''],
            'jq named groups' => ['jq -n \'("a" * 400000) | [match("(?<x>a)"; "g")] | length\''],
            'awk position of a long string' => [
                'awk \'BEGIN { s = "a"; while (i++ < 20) s = s s; print index(s, substr(s, 1, 500000) "b") }\'',
            ],
        ];
    }

    /**
     * Limits also apply inside a single step of a program.
     *
     * @dataProvider long_step_provider
     * @param string $script
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('long_step_provider')]
    public function test_limits_inside_a_step(string $script): void {
        $start = microtime(true);
        $result = (new interpreter(filesystem::from_seed([]), 1))->run($script);
        $this->assertLessThan(3, microtime(true) - $start);
        $this->assertSame(124, $result['exit'], $result['stderr']);
        $this->assertStringStartsWith('sandbox: ', $result['stderr']);
    }

    /**
     * Commands that repeat a large text many times.
     *
     * @return array
     */
    public static function large_text_provider(): array {
        $file = 'seq 1 290000 > a; ';
        $match = str_repeat('&', 2000);
        return [
            'seq' => ['seq 1 2000000'],
            'seq with a format' => ['seq -f "%1000.0f" 1 2000000'],
            'nl with a long separator' => [$file . 'nl -s ' . str_repeat('x', 60000) . ' a'],
            'sort of one file named many times' => [$file . 'sort' . str_repeat(' a', 40)],
            'cut of one file named many times' => [$file . 'cut -c1' . str_repeat(' a', 40)],
            'cat of one file named many times' => [$file . 'cat' . str_repeat(' a', 200)],
            'sed that repeats the match' => ["echo xxxxxxxxxx | sed 's/.*/$match/;s/.*/$match/'"],
            'jq join' => ['jq -n \'[range(200000)|""] | join("x" * 1500)\''],
        ];
    }

    /**
     * A large result is refused before it is built, so a script cannot use up the memory of the server process.
     *
     * @dataProvider large_text_provider
     * @param string $script
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('large_text_provider')]
    public function test_memory_of_large_texts(string $script): void {
        $before = memory_get_peak_usage();
        $result = (new interpreter(filesystem::from_seed([]), 10))->run($script);
        $this->assertSame(124, $result['exit'], $result['stderr']);
        $this->assertLessThan(200000000, memory_get_peak_usage() - $before);
    }

    /**
     * The time limit applies to a command that writes the same files over and over again.
     */
    public function test_time_limit_of_many_writes(): void {
        $start = microtime(true);
        $script = 'seq 1 200000 > a; cat a | tee -a' . str_repeat(' b', 20000);
        $result = (new interpreter(filesystem::from_seed([]), 0.5))->run($script);
        $this->assertSame("sandbox: execution time limit reached\n", $result['stderr']);
        $this->assertLessThan(3, microtime(true) - $start);
    }

    /**
     * Ordinary programs that use the same functions give the same results here and in the browser.
     */
    public function test_shared_results(): void {
        $fixture = json_decode(file_get_contents(__DIR__ . '/fixtures/shell_limits.json'), true);
        foreach ($fixture['results'] as $case) {
            $result = (new interpreter(filesystem::from_seed([]), 10))->run($case['command']);
            $this->assertSame([$case['stdout'], $case['exit']], [$result['stdout'], $result['exit']], $case['command']);
        }
    }

    /**
     * The deadline applies to a single long-running command as well.
     */
    public function test_time_limit(): void {
        $shell = new interpreter(filesystem::from_seed(['files' => [['path' => '/home/student/a', 'content' => "x\n"]]]), 0.05);
        $this->assertSame("sandbox: execution time limit reached\n", $shell->run("sed ':a;ba' a")['stderr']);
    }

    /**
     * A shell remains usable after a run was stopped.
     */
    public function test_run_after_limit(): void {
        $shell = $this->shell();
        $shell->run('sudo true; while true; do :; done');
        $this->assertSame("ok\n", $shell->run('echo ok')['stdout']);
    }

    /**
     * Commands never reach the real system.
     */
    public function test_no_access_to_the_real_system(): void {
        $file = make_request_directory() . '/real.txt';
        file_put_contents($file, "real\n");
        $result = $this->shell()->run("cat $file; echo x > $file; rm $file; awk 'BEGIN { system(\"rm $file\") }'");
        $this->assertSame('', $result['stdout']);
        $this->assertSame("real\n", file_get_contents($file));
    }
}
