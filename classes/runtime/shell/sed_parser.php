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
 * Parser for sed scripts.
 *
 * Produces a flat list of instructions. Blocks and branches are resolved to instruction indexes, so running a script needs
 * no recursion.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sed_parser {
    /** @var int Exit status for a jump to a label that does not exist. */
    private const BAD_LABEL = 4;

    /** @var string Script text. */
    private string $src;

    /** @var int Current offset. */
    private int $pos = 0;

    /** @var array List of instructions. */
    private array $program = [];

    /** @var int[] Indexes of the open blocks. */
    private array $blocks = [];

    /** @var array<string, int> Label positions. */
    private array $labels = [];

    /**
     * Create a parser.
     *
     * @param string $script
     * @param int $flags Regular expression flags for all patterns.
     */
    private function __construct(
        string $script,
        /** @var int Regular expression flags for all patterns. */
        private readonly int $flags
    ) {
        $this->src = $script;
    }

    /**
     * Parse a script.
     *
     * @param string $script
     * @param bool $extended Whether patterns use extended syntax (sed -E).
     * @return array List of instructions with keys from, to, negate, name and command-specific ones.
     * @throws shell_error On syntax errors.
     */
    public static function parse(string $script, bool $extended): array {
        $parser = new self($script, regex::SEDCLASS | ($extended ? regex::EXTENDED : 0));
        try {
            return $parser->parse_script();
        } catch (limit_error $e) {
            throw $e;
        } catch (shell_error $e) {
            if ($e->getCode() === self::BAD_LABEL) {
                throw $e;
            }
            throw new shell_error('-e expression #1, char ' . min($parser->pos, strlen($script)) . ': ' . $e->getMessage(), 1);
        }
    }

    /**
     * Parse all commands and resolve labels.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_script(): array {
        while (true) {
            $this->pos += strspn($this->src, " \t\n;", $this->pos);
            if ($this->pos >= strlen($this->src)) {
                break;
            }
            $this->parse_command();
        }
        if ($this->blocks) {
            $this->pos = 0;
            throw new shell_error('unmatched \'{\'');
        }
        foreach ($this->program as $i => $instruction) {
            if (in_array($instruction['name'], ['b', 't', 'T'], true)) {
                $label = $instruction['label'];
                if ($label !== '' && !isset($this->labels[$label])) {
                    throw new shell_error("can't find label for jump to '" . $label . "'", self::BAD_LABEL);
                }
                $this->program[$i]['target'] = $label === '' ? count($this->program) : $this->labels[$label];
            }
        }
        return $this->program;
    }

    /**
     * Current character, or an empty string at the end.
     *
     * @return string
     */
    private function peek(): string {
        return $this->src[$this->pos] ?? '';
    }

    /**
     * Skip blanks.
     *
     * @return void
     */
    private function skip_blanks(): void {
        $this->pos += strspn($this->src, " \t", $this->pos);
    }

    /**
     * Parse one command with its addresses.
     *
     * @return void
     * @throws shell_error
     */
    private function parse_command(): void {
        $from = $this->parse_address();
        $to = null;
        $this->skip_blanks();
        if ($from !== null && $this->peek() === ',') {
            $this->pos++;
            $this->skip_blanks();
            $to = $this->parse_address(true) ?? throw new shell_error('unexpected \',\'');
            $this->skip_blanks();
        }
        if ($from !== null && $from[0] === 'line' && $from[1] === 0 && ($to === null || $to[0] !== 'regex')) {
            throw new shell_error('invalid usage of line address 0');
        }
        $negate = false;
        while ($this->peek() === '!') {
            $negate = true;
            $this->pos++;
            $this->skip_blanks();
        }
        $name = $this->peek();
        $this->pos++;
        if ($name === '') {
            throw new shell_error('missing command');
        }
        $instruction = ['from' => $from, 'to' => $to, 'negate' => $negate, 'name' => $name];
        if ($name === '#') {
            $this->read_line();
            return;
        }
        if ($name === '}') {
            if (!$this->blocks) {
                throw new shell_error('unexpected \'}\'');
            }
            $this->program[array_pop($this->blocks)]['end'] = count($this->program);
            $this->end_command();
            return;
        }
        if ($name === ':') {
            $this->skip_blanks();
            $label = $this->read_label();
            if ($label === '' || $from !== null) {
                throw new shell_error($label === '' ? '":" lacks a label' : ': doesn\'t want any addresses');
            }
            $this->labels[$label] = count($this->program);
            return;
        }
        $this->program[] = $instruction + $this->parse_arguments($name);
    }

    /**
     * Parse what follows the command letter.
     *
     * @param string $name
     * @return array
     * @throws shell_error
     */
    private function parse_arguments(string $name): array {
        switch ($name) {
            case '{':
                $this->blocks[] = count($this->program);
                return ['end' => 0];
            case 's':
                return $this->parse_substitute();
            case 'y':
                return $this->parse_transliterate();
            case 'a':
            case 'i':
            case 'c':
                return ['text' => $this->parse_text()];
            case 'b':
            case 't':
            case 'T':
                $this->skip_blanks();
                return ['label' => $this->read_label()];
            case 'r':
            case 'w':
                $this->skip_blanks();
                $file = $this->read_line();
                if ($file === '') {
                    throw new shell_error('missing filename in r/R/w/W commands');
                }
                return ['file' => $file];
            case 'q':
            case 'Q':
            case 'l':
                $this->skip_blanks();
                $digits = strspn($this->src, '0123456789', $this->pos);
                $code = (int)substr($this->src, $this->pos, min($digits, 9));
                $this->pos += $digits;
                $this->end_command();
                return ['code' => $code];
        }
        if (!str_contains('=dDgGhHnNpPxz', $name)) {
            throw new shell_error('unknown command: \'' . $name . "'");
        }
        $this->end_command();
        return [];
    }

    /**
     * Require the end of a command.
     *
     * @return void
     * @throws shell_error
     */
    private function end_command(): void {
        $this->skip_blanks();
        $c = $this->peek();
        if ($c === '' || $c === ';' || $c === "\n" || $c === '}' || $c === '#') {
            return;
        }
        throw new shell_error('extra characters after command');
    }

    /**
     * Read the rest of the line.
     *
     * @return string
     */
    private function read_line(): string {
        $length = strcspn($this->src, "\n", $this->pos);
        $line = substr($this->src, $this->pos, $length);
        $this->pos += $length;
        return $line;
    }

    /**
     * Read a label up to a semicolon, blank or newline.
     *
     * @return string
     */
    private function read_label(): string {
        $length = strcspn($this->src, "; \t\n}", $this->pos);
        $label = substr($this->src, $this->pos, $length);
        $this->pos += $length;
        return $label;
    }

    /**
     * Parse an address.
     *
     * @param bool $second Whether it is the end of a range, which also allows +n and ~n.
     * @return array|null [kind, value...] or null when there is none.
     * @throws shell_error
     */
    private function parse_address(bool $second = false): ?array {
        $c = $this->peek();
        if (preg_match($second ? '/\G([+~]?)(\d{1,9})/' : '/\G()(\d{1,9})(?:~(\d{1,9}))?/', $this->src, $m, 0, $this->pos)) {
            $this->pos += strlen($m[0]);
            if (isset($m[3])) {
                return ['step', (int)$m[2], (int)$m[3]];
            }
            return [['' => 'line', '+' => 'plus', '~' => 'multiple'][$m[1]], (int)$m[2]];
        }
        if ($c === '$') {
            $this->pos++;
            return ['last'];
        }
        if ($c !== '/' && $c !== '\\') {
            return null;
        }
        $this->pos += $c === '\\' ? 1 : 0;
        $delimiter = $this->peek();
        $this->pos++;
        $pattern = $this->read_delimited($delimiter, true);
        $flags = 0;
        while (in_array($this->peek(), ['I', 'M'], true)) {
            $flags |= $this->peek() === 'I' ? regex::ICASE : 0;
            $this->pos++;
        }
        return ['regex', $this->compile($pattern, $flags)];
    }

    /**
     * Compile a pattern; an empty one stands for the last pattern used.
     *
     * @param string $pattern
     * @param int $flags
     * @return regex|null
     */
    private function compile(string $pattern, int $flags): ?regex {
        return $pattern === '' ? null : new regex($pattern, $this->flags | $flags);
    }

    /**
     * Read text up to an unescaped delimiter and consume the delimiter.
     *
     * @param string $delimiter
     * @param bool $isregex Whether delimiters inside bracket expressions are literal.
     * @return string
     * @throws shell_error When the delimiter is missing.
     */
    private function read_delimited(string $delimiter, bool $isregex): string {
        if ($delimiter === '' || $delimiter === "\n" || $delimiter === '\\') {
            throw new shell_error('unterminated address regex');
        }
        $out = '';
        $length = strlen($this->src);
        while ($this->pos < $length) {
            $c = $this->src[$this->pos++];
            if ($c === $delimiter) {
                return $out;
            }
            if ($c === '\\' && $this->pos < $length) {
                $next = $this->src[$this->pos++];
                // An escaped delimiter stands for the character itself.
                $out .= $next === $delimiter ? ($isregex || $next !== '&' ? $next : '\\&') : '\\' . $next;
                continue;
            }
            if ($c === '[' && $isregex && preg_match('/\G\^?\]?(?:\[:[a-z]+:\]|[^\]\n])*\]/', $this->src, $m, 0, $this->pos)) {
                $out .= $c . $m[0];
                $this->pos += strlen($m[0]);
                continue;
            }
            $out .= $c;
        }
        throw new shell_error('unterminated \'s\' command');
    }

    /**
     * Parse the arguments of the s command.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_substitute(): array {
        $delimiter = $this->peek();
        $this->pos++;
        $pattern = $this->read_delimited($delimiter, true);
        $replacement = $this->read_delimited($delimiter, false);
        $options = ['global' => false, 'which' => 1, 'print' => false, 'file' => null];
        $flags = 0;
        while (($c = $this->peek()) !== '') {
            if (ctype_digit($c)) {
                $digits = strspn($this->src, '0123456789', $this->pos);
                $options['which'] = (int)substr($this->src, $this->pos, min($digits, 9));
                if ($options['which'] === 0) {
                    throw new shell_error('number option to \'s\' command may not be zero');
                }
                $this->pos += $digits;
                continue;
            }
            if ($c === 'w') {
                $this->pos++;
                $this->skip_blanks();
                $options['file'] = $this->read_line();
                break;
            }
            if (!str_contains('gpiI', $c)) {
                break;
            }
            $options['global'] = $options['global'] || $c === 'g';
            $options['print'] = $options['print'] || $c === 'p';
            $flags |= $c === 'i' || $c === 'I' ? regex::ICASE : 0;
            $this->pos++;
        }
        if (!in_array($this->peek(), ['', ';', "\n", '}', '#', ' ', "\t"], true)) {
            $this->pos++;
            throw new shell_error('unknown option to \'s\'');
        }
        $this->end_command();
        // Each reference must have its group. An empty pattern reuses an earlier one, which is not known here.
        $regex = $this->compile($pattern, $flags);
        if ($regex !== null && preg_match_all('/\\\\(?:([1-9])|.)/s', $replacement, $references)) {
            $highest = (int)max($references[1]);
            if ($highest > $regex->groups()) {
                throw new shell_error('invalid reference \\' . $highest . ' on \'s\' command\'s RHS');
            }
        }
        return ['regex' => $regex, 'replacement' => $replacement] + $options;
    }

    /**
     * Parse the arguments of the y command.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_transliterate(): array {
        $delimiter = $this->peek();
        $this->pos++;
        $sets = [];
        for ($i = 0; $i < 2; $i++) {
            $text = $this->read_delimited($delimiter, false);
            $text = strtr($text, ['\\\\' => '\\', '\\n' => "\n", '\\t' => "\t"]);
            $sets[] = command::chars($text);
        }
        if (count($sets[0]) !== count($sets[1])) {
            throw new shell_error('strings for \'y\' command are different lengths');
        }
        $this->end_command();
        return ['map' => $sets[0] ? array_combine($sets[0], $sets[1]) : []];
    }

    /**
     * Parse the text of a, i and c, in the one-line and the classic multi-line form.
     *
     * @return string Text including the final newline.
     * @throws shell_error
     */
    private function parse_text(): string {
        $this->skip_blanks();
        if (preg_match('/\G\\\\[ \t]*\n/', $this->src, $m, 0, $this->pos)) {
            $this->pos += strlen($m[0]);
        } else if ($this->peek() === '\\') {
            // A backslash before one-line text keeps its leading blanks.
            $this->pos++;
        }
        if ($this->pos >= strlen($this->src)) {
            throw new shell_error('expected \\ after \'a\', \'c\' or \'i\'');
        }
        $text = '';
        while ($this->pos < strlen($this->src)) {
            $c = $this->src[$this->pos++];
            if ($c === "\n") {
                break;
            }
            if ($c === '\\' && $this->pos < strlen($this->src)) {
                $c = $this->src[$this->pos++];
                $c = ['t' => "\t", 'n' => "\n"][$c] ?? $c;
            }
            $text .= $c;
        }
        return $text . "\n";
    }
}
