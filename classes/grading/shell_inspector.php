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

namespace qtype_sandbox\grading;

use qtype_sandbox\runtime\shell\parser;
use qtype_sandbox\runtime\shell\shell_error;

/**
 * Finds commands, options and operators in a shell script without running it.
 *
 * Commands inside substitutions, "bash -c", sudo, xargs and find -exec are found as well. A command whose name comes from a
 * variable is not.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class shell_inspector {
    /** @var string[] Compound commands that a pattern can name. */
    private const KEYWORDS = ['if', 'for', 'while', 'until'];

    /** @var int How deep scripts inside scripts are read. */
    private const MAX_DEPTH = 20;

    /** @var int Number of words in which commands run by other commands are looked for. */
    private const MAX_PREFIX = 40;

    /** @var string[] Options of find that run a command. */
    private const FIND_ACTIONS = ['-exec', '-execdir', '-ok', '-okdir'];

    /** @var array<string, bool> Operators and compound commands in the script. */
    private array $features = [];

    /** @var array Pipelines, each a list of commands, each a list of words (null for a word with a variable part). */
    private array $pipelines = [];

    /** @var int Current depth of scripts inside scripts. */
    private int $depth = 0;

    /**
     * Read a script.
     *
     * @param string $script A script with a syntax error has no commands, because the shell would not run any.
     */
    public function __construct(string $script) {
        $this->read($script);
    }

    /**
     * Whether the script contains a command, a pipeline, an operator or a compound command.
     *
     * Short options match in any order and combination: "rm -rf" finds "rm -f -r dir".
     *
     * @param string $pattern For example "grep -E", "sort | uniq -c", ">>" or "while".
     * @return bool|null Null when the pattern itself has a syntax error.
     */
    public function contains(string $pattern): ?bool {
        $pattern = trim($pattern);
        if (in_array($pattern, self::KEYWORDS, true) || preg_match('/^[|&<>;][|&<>]*$|^2>/', $pattern)) {
            return isset($this->features[$pattern]);
        }
        try {
            $list = parser::parse($pattern);
        } catch (shell_error $e) {
            return null;
        }
        $wanted = array_map(self::words(...), $list['items'][0]['first']['commands'] ?? []);
        if (!$wanted) {
            return null;
        }
        foreach ($this->pipelines as $pipeline) {
            for ($start = 0; $start + count($wanted) <= count($pipeline); $start++) {
                if (self::matches($wanted, array_slice($pipeline, $start, count($wanted)))) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Read a script or a script inside a script.
     *
     * @param string $script
     * @return void
     */
    private function read(string $script): void {
        if ($this->depth >= self::MAX_DEPTH) {
            return;
        }
        $this->depth++;
        try {
            $this->read_list(parser::parse($script));
        } catch (shell_error $e) {
            // Nothing in this part would run.
            $this->depth--;
            return;
        }
        $this->depth--;
    }

    /**
     * Read a list of commands.
     *
     * @param array $list
     * @return void
     */
    private function read_list(array $list): void {
        foreach ($list['items'] as $item) {
            $this->read_pipeline($item['first']);
            foreach ($item['rest'] as [$operator, $pipeline]) {
                $this->features[$operator] = true;
                $this->read_pipeline($pipeline);
            }
        }
    }

    /**
     * Read a pipeline.
     *
     * @param array $pipeline
     * @return void
     */
    private function read_pipeline(array $pipeline): void {
        if (count($pipeline['commands']) > 1) {
            $this->features['|'] = true;
        }
        $this->pipelines[] = array_map(self::words(...), $pipeline['commands']);
        foreach ($pipeline['commands'] as $command) {
            foreach ($command['redirects'] as $redirect) {
                $this->features[$redirect['op']] = true;
                $this->read_words([$redirect['target'] ?? []]);
            }
            if ($command['type'] === 'simple') {
                $this->read_words($command['words']);
                $this->read_words(array_column($command['assigns'], 'value'));
                $this->read_nested(self::words($command));
            } else {
                $this->read_compound($command);
            }
        }
    }

    /**
     * Read a compound command.
     *
     * @param array $command
     * @return void
     */
    private function read_compound(array $command): void {
        $this->features[!empty($command['until']) ? 'until' : $command['type']] = true;
        $this->read_words($command['words'] ?? []);
        $lists = array_merge(
            [$command['cond'] ?? null, $command['body'] ?? null, $command['else'] ?? null],
            ...($command['branches'] ?? [])
        );
        array_map($this->read_list(...), array_filter($lists));
    }

    /**
     * Read the command substitutions inside words.
     *
     * @param array $words
     * @return void
     */
    private function read_words(array $words): void {
        foreach (array_merge(...array_values($words)) as $segment) {
            if ($segment['k'] === 'cmd') {
                $this->read($segment['v']);
            }
        }
    }

    /**
     * Read the commands that another command runs.
     *
     * @param array $words
     * @return void
     */
    private function read_nested(array $words): void {
        $runs = false;
        $finds = false;
        foreach (array_slice($words, 0, self::MAX_PREFIX) as $i => $word) {
            // Which words belong to the options of xargs is not known here, so every later word may start its command.
            $starts = $i === 0 || $runs || ($finds && in_array($words[$i - 1], self::FIND_ACTIONS, true));
            if (!$starts || $word === null || str_starts_with($word, '-')) {
                continue;
            }
            $command = array_slice($words, $i);
            $command[0] = basename($word);
            if ($i > 0) {
                $this->pipelines[] = [$command];
            }
            $runs = $runs || in_array($command[0], ['sudo', 'xargs'], true);
            $finds = $finds || $command[0] === 'find';
            $this->read_variant($command);
        }
    }

    /**
     * Read the script of "bash -c", and egrep and fgrep as the grep they stand for.
     *
     * @param array $words
     * @return void
     */
    private function read_variant(array $words): void {
        if ($words[0] === 'sh' || $words[0] === 'bash') {
            $option = array_search('-c', $words, true);
            $this->read($option === false ? '' : (string)($words[$option + 1] ?? ''));
        } else if ($words[0] === 'egrep' || $words[0] === 'fgrep') {
            $this->pipelines[] = [array_merge(['grep', $words[0] === 'egrep' ? '-E' : '-F'], array_slice($words, 1))];
        }
    }

    /**
     * The words of a simple command; the name comes without its directory.
     *
     * @param array $command
     * @return array Empty for a compound command.
     */
    private static function words(array $command): array {
        if ($command['type'] !== 'simple') {
            return [];
        }
        $words = array_map(fn(array $segments): ?string => array_diff(array_column($segments, 'k'), ['lit']) ? null
            : implode('', array_column($segments, 'v')), $command['words']);
        if (isset($words[0])) {
            $words[0] = basename($words[0]);
        }
        return $words;
    }

    /**
     * Whether commands match the commands of a pattern one by one.
     *
     * @param array $wanted
     * @param array $commands
     * @return bool
     */
    private static function matches(array $wanted, array $commands): bool {
        foreach ($wanted as $i => $words) {
            if (($words[0] ?? null) !== ($commands[$i][0] ?? '')) {
                return false;
            }
            foreach (array_slice($words, 1) as $word) {
                if (!self::has_argument($commands[$i], (string)$word)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Whether a command has an argument or option.
     *
     * @param array $words
     * @param string $wanted
     * @return bool
     */
    private static function has_argument(array $words, string $wanted): bool {
        $arguments = array_filter(array_slice($words, 1), is_string(...));
        if (in_array($wanted, $arguments, true)) {
            return true;
        }
        if (str_starts_with($wanted, '--')) {
            return (bool)array_filter($arguments, fn(string $word): bool => str_starts_with($word, $wanted . '='));
        }
        if (strlen($wanted) < 2 || $wanted[0] !== '-' || $words[0] === 'find') {
            return false;
        }
        $options = implode('', array_filter($arguments, fn(string $word): bool => (bool)preg_match('/^-[^-]/', $word)));
        return !array_diff(str_split(substr($wanted, 1)), str_split($options));
    }
}
