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
 * Lexer and recursive-descent parser for the POSIX shell subset the sandbox supports.
 *
 * Supported: simple commands, assignments, pipes, && || ; and newlines, redirections (< > >> 2> 2>> 2>&1 >&2 &>),
 * single and double quotes, backslash escapes, $VAR ${VAR} $? $# $1..$9 $@, $(...) and `...`, $((...)),
 * comments, if/elif/else/fi, for/in/do/done, while/until/do/done and { ...; } groups.
 *
 * The AST is plain arrays so it can be compared with the JavaScript parser in tests.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class parser {
    /** @var string[] Redirection operators (1> and 1>> are read as > and >>). */
    private const REDIRECTS = ['>', '>>', '<', '<<<', '2>', '2>>', '2>&1', '>&2', '&>', '&>>'];

    /** @var string The character that starts and ends an old-style command substitution. */
    private const BACKQUOTE = "\x60";

    /** @var string[] Operator tokens, longer ones first. */
    private const OPERATORS = ['1>&2', '2>&1', '>&2', '&>>', '1>>', '2>>', '<<<', '&&', '||', '>>', '<<', ';;', '1>', '2>',
        '&>', '|', ';', '>', '<', '(', ')', '&'];

    /** @var int Maximum nesting of compound commands. */
    private const MAX_NESTING = 100;

    /** @var int Current nesting of compound commands. */
    private int $nesting = 0;

    /** @var string Source text. */
    private string $src;

    /** @var int Current byte offset in the source. */
    private int $pos = 0;

    /** @var array List of tokens. */
    private array $tokens = [];

    /** @var int Current token index. */
    private int $tok = 0;

    /**
     * Parse a script into an AST.
     *
     * @param string $src
     * @return array The list node.
     * @throws shell_error On syntax errors.
     */
    public static function parse(string $src): array {
        $p = new self();
        $p->src = $src;
        $p->tokens = $p->lex();
        $list = $p->parse_list(['']);
        if ($p->peek()['t'] !== 'eof') {
            throw new shell_error("syntax error near unexpected token '" . $p->token_text($p->peek()) . "'");
        }
        return $list;
    }

    /**
     * Split the source into tokens.
     *
     * @return array
     * @throws shell_error
     */
    private function lex(): array {
        $tokens = [];
        $len = strlen($this->src);
        while (true) {
            // Skip blanks and line continuations.
            while ($this->pos < $len) {
                $c = $this->src[$this->pos];
                if ($c === ' ' || $c === "\t" || $c === "\r") {
                    $this->pos++;
                } else if ($c === '\\' && ($this->src[$this->pos + 1] ?? '') === "\n") {
                    $this->pos += 2;
                } else {
                    break;
                }
            }
            if ($this->pos >= $len) {
                $tokens[] = ['t' => 'eof'];
                return $tokens;
            }
            $c = $this->src[$this->pos];
            if ($c === '#') {
                while ($this->pos < $len && $this->src[$this->pos] !== "\n") {
                    $this->pos++;
                }
                continue;
            }
            if ($c === "\n") {
                $tokens[] = ['t' => 'op', 'v' => "\n"];
                $this->pos++;
                continue;
            }
            $op = $this->match_operator();
            if ($op !== null) {
                $tokens[] = ['t' => 'op', 'v' => $op];
                continue;
            }
            $tokens[] = $this->lex_word();
        }
    }

    /**
     * Match an operator at the current position.
     *
     * @return string|null
     */
    private function match_operator(): ?string {
        foreach (self::OPERATORS as $op) {
            if (substr_compare($this->src, $op, $this->pos, strlen($op)) === 0) {
                if (ctype_digit($op[0])) {
                    // A digit belongs to the operator only at the start of a word.
                    $prev = $this->pos > 0 ? $this->src[$this->pos - 1] : ' ';
                    if (!in_array($prev, [' ', "\t", "\n", ';', '|', '&'], true)) {
                        continue;
                    }
                }
                $this->pos += strlen($op);
                return $op[0] === '1' ? substr($op, 1) : $op;
            }
        }
        return null;
    }

    /**
     * Read one word made of literal, quoted and substitution segments.
     *
     * @return array
     * @throws shell_error
     */
    private function lex_word(): array {
        $segments = [];
        $lit = '';
        $len = strlen($this->src);
        $flush = function () use (&$segments, &$lit): void {
            if ($lit !== '') {
                $segments[] = ['k' => 'lit', 'v' => $lit, 'q' => false];
                $lit = '';
            }
        };
        while ($this->pos < $len) {
            $c = $this->src[$this->pos];
            if (in_array($c, [' ', "\t", "\n", "\r", ';', '|', '&', '<', '>', '(', ')'], true)) {
                break;
            }
            if ($c === '\\') {
                // A backslash at the very end stands for itself.
                $flush();
                $segments[] = ['k' => 'lit', 'v' => $this->src[$this->pos + 1] ?? '\\', 'q' => true];
                $this->pos += 2;
                continue;
            }
            if ($c === "'") {
                $end = strpos($this->src, "'", $this->pos + 1);
                if ($end === false) {
                    throw new shell_error("unexpected EOF while looking for matching '''");
                }
                $flush();
                $segments[] = ['k' => 'lit', 'v' => substr($this->src, $this->pos + 1, $end - $this->pos - 1), 'q' => true];
                $this->pos = $end + 1;
                continue;
            }
            if ($c === '"') {
                $flush();
                $this->pos++;
                array_push($segments, ...$this->lex_double_quoted());
                continue;
            }
            if ($c === '$' && preg_match("/\\G\\\$'((?:[^'\\\\]|\\\\.)*)'/s", $this->src, $m, 0, $this->pos)) {
                $flush();
                $text = str_replace("\\'", "'", $m[1]);
                $segments[] = ['k' => 'lit', 'v' => format::escapes($text, false)[0], 'q' => true];
                $this->pos += strlen($m[0]);
                continue;
            }
            if ($c === '$' || $c === self::BACKQUOTE) {
                $sub = $this->lex_dollar(false);
                if ($sub !== null) {
                    $flush();
                    $segments[] = $sub;
                    continue;
                }
                $lit .= $c;
                $this->pos++;
                continue;
            }
            $lit .= $c;
            $this->pos++;
        }
        $flush();
        return ['t' => 'word', 'v' => $segments];
    }

    /**
     * Segments of a text that is expanded like the inside of double quotes.
     *
     * @param string $text
     * @return array
     */
    public static function quoted(string $text): array {
        $lexer = new self();
        $lexer->src = str_replace('"', '', $text) . '"';
        return $lexer->lex_double_quoted();
    }

    /**
     * Read the inside of a double-quoted string (opening quote already consumed).
     *
     * @return array Segments.
     * @throws shell_error
     */
    private function lex_double_quoted(): array {
        $segments = [];
        $lit = '';
        $len = strlen($this->src);
        while (true) {
            if ($this->pos >= $len) {
                throw new shell_error('unexpected EOF while looking for matching \'"\'');
            }
            $c = $this->src[$this->pos];
            if ($c === '"') {
                $this->pos++;
                break;
            }
            if ($c === '\\' && $this->pos + 1 < $len && str_contains(self::BACKQUOTE . '$"\\' . "\n", $this->src[$this->pos + 1])) {
                if ($this->src[$this->pos + 1] !== "\n") {
                    $lit .= $this->src[$this->pos + 1];
                }
                $this->pos += 2;
                continue;
            }
            if ($c === '$' || $c === self::BACKQUOTE) {
                $sub = $this->lex_dollar(true);
                if ($sub !== null) {
                    if ($lit !== '') {
                        $segments[] = ['k' => 'lit', 'v' => $lit, 'q' => true];
                        $lit = '';
                    }
                    $segments[] = $sub;
                    continue;
                }
            }
            $lit .= $c;
            $this->pos++;
        }
        // An empty "" still produces an (empty) argument.
        if ($lit !== '' || !$segments) {
            $segments[] = ['k' => 'lit', 'v' => $lit, 'q' => true];
        }
        return $segments;
    }

    /**
     * Read a $-expansion or backquote substitution at the current position.
     *
     * @param bool $quoted Whether it appears inside double quotes.
     * @return array|null Segment or null when the $ is literal.
     * @throws shell_error
     */
    private function lex_dollar(bool $quoted): ?array {
        $src = $this->src;
        $len = strlen($src);
        if ($src[$this->pos] === self::BACKQUOTE) {
            if (!preg_match('/\G\x60((?:[^\x60\\\\]|\\\\.)*+)\x60/s', $src, $m, 0, $this->pos)) {
                throw new shell_error('unexpected EOF while looking for matching ' . self::BACKQUOTE);
            }
            $body = (string)preg_replace('/\\\\([$\x60\\\\])/', '$1', $m[1]);
            $this->pos += strlen($m[0]);
            return ['k' => 'cmd', 'v' => $body, 'q' => $quoted];
        }
        $next = $src[$this->pos + 1] ?? '';
        if ($next === '(' && ($src[$this->pos + 2] ?? '') === '(') {
            $start = $this->pos + 3;
            $depth = 2;
            $i = $start;
            while ($i < $len && $depth > 0) {
                if ($src[$i] === '(') {
                    $depth++;
                } else if ($src[$i] === ')') {
                    $depth--;
                }
                $i++;
            }
            if ($depth !== 0) {
                throw new shell_error('unexpected EOF while looking for matching \'))\'');
            }
            $this->pos = $i;
            return ['k' => 'arith', 'v' => substr($src, $start, $i - 2 - $start), 'q' => $quoted];
        }
        if ($next === '(') {
            $start = $this->pos + 2;
            $depth = 1;
            $i = $start;
            $inquote = '';
            while ($i < $len && $depth > 0) {
                $ch = $src[$i];
                if ($inquote !== '') {
                    if ($ch === $inquote) {
                        $inquote = '';
                    } else if ($ch === '\\' && $inquote === '"') {
                        $i++;
                    }
                } else if ($ch === "'" || $ch === '"') {
                    $inquote = $ch;
                } else if ($ch === '\\') {
                    $i++;
                } else if ($ch === '(') {
                    $depth++;
                } else if ($ch === ')') {
                    $depth--;
                }
                $i++;
            }
            if ($depth !== 0) {
                throw new shell_error('unexpected EOF while looking for matching \')\'');
            }
            $this->pos = $i;
            return ['k' => 'cmd', 'v' => substr($src, $start, $i - 1 - $start), 'q' => $quoted];
        }
        if ($next === '{') {
            $end = strpos($src, '}', $this->pos + 2);
            if ($end === false) {
                throw new shell_error('bad substitution');
            }
            $name = substr($src, $this->pos + 2, $end - $this->pos - 2);
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*|[0-9]+|[?#@$])$/', $name)) {
                throw new shell_error('${' . $name . '}: bad substitution');
            }
            $this->pos = $end + 1;
            return ['k' => 'var', 'v' => $name, 'q' => $quoted];
        }
        if (preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*|[0-9?#@$])/', $src, $m, 0, $this->pos)) {
            $this->pos += strlen($m[0]);
            return ['k' => 'var', 'v' => $m[1], 'q' => $quoted];
        }
        return null;
    }

    /**
     * Current token.
     *
     * @return array
     */
    private function peek(): array {
        return $this->tokens[$this->tok];
    }

    /**
     * Whether the current token is the given operator.
     *
     * @param string $op
     * @return bool
     */
    private function is_op(string $op): bool {
        $t = $this->peek();
        return $t['t'] === 'op' && $t['v'] === $op;
    }

    /**
     * Plain text of an unquoted literal word, or null.
     *
     * @param array $token
     * @return string|null
     */
    private static function plain(array $token): ?string {
        if ($token['t'] !== 'word' || count($token['v']) !== 1) {
            return null;
        }
        $seg = $token['v'][0];
        return ($seg['k'] === 'lit' && !$seg['q']) ? $seg['v'] : null;
    }

    /**
     * Whether the current token is the given reserved word.
     *
     * @param string $word
     * @return bool
     */
    private function is_keyword(string $word): bool {
        return self::plain($this->peek()) === $word;
    }

    /**
     * Text of a token for error messages.
     *
     * @param array $token
     * @return string
     */
    private function token_text(array $token): string {
        if ($token['t'] === 'op') {
            return $token['v'] === "\n" ? 'newline' : $token['v'];
        }
        if ($token['t'] === 'eof') {
            return 'end of file';
        }
        return implode('', array_map(fn($s) => (string)$s['v'], $token['v']));
    }

    /**
     * Skip newline tokens.
     *
     * @return void
     */
    private function skip_newlines(): void {
        while ($this->is_op("\n")) {
            $this->tok++;
        }
    }

    /**
     * Parse a list of and-or items until one of the terminator keywords.
     *
     * @param string[] $terminators Reserved words that end the list ('' means end of input).
     * @return array
     * @throws shell_error
     */
    private function parse_list(array $terminators): array {
        $items = [];
        while (true) {
            $this->skip_newlines();
            $t = $this->peek();
            if ($t['t'] === 'eof') {
                break;
            }
            $word = self::plain($t);
            if ($word !== null && in_array($word, $terminators, true)) {
                break;
            }
            if ($t['t'] === 'op' && $t['v'] === ')' && in_array(')', $terminators, true)) {
                break;
            }
            $items[] = $this->parse_and_or();
            if ($this->is_op('&')) {
                // Background jobs are not supported; run them in the foreground.
                $this->tok++;
            } else if ($this->is_op(';')) {
                $this->tok++;
            }
        }
        if (!$items && $terminators !== ['']) {
            throw new shell_error("syntax error near unexpected token '" . $this->token_text($this->peek()) . "'");
        }
        return ['type' => 'list', 'items' => $items];
    }

    /**
     * Parse pipelines joined by && and ||.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_and_or(): array {
        $node = ['type' => 'andor', 'first' => $this->parse_pipeline(), 'rest' => []];
        while ($this->is_op('&&') || $this->is_op('||')) {
            $op = $this->peek()['v'];
            $this->tok++;
            $this->skip_newlines();
            $node['rest'][] = [$op, $this->parse_pipeline()];
        }
        return $node;
    }

    /**
     * Parse commands joined by |.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_pipeline(): array {
        $negate = false;
        if ($this->is_keyword('!')) {
            $negate = true;
            $this->tok++;
        }
        $commands = [$this->parse_command()];
        while ($this->is_op('|')) {
            $this->tok++;
            $this->skip_newlines();
            $commands[] = $this->parse_command();
        }
        return ['type' => 'pipeline', 'negate' => $negate, 'commands' => $commands];
    }

    /**
     * Expect a reserved word.
     *
     * @param string $word
     * @return void
     * @throws shell_error
     */
    private function expect_keyword(string $word): void {
        $this->skip_newlines();
        if (!$this->is_keyword($word)) {
            throw new shell_error("syntax error near unexpected token '" . $this->token_text($this->peek()) . "'");
        }
        $this->tok++;
    }

    /**
     * Parse one command, limiting how deep commands can nest.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_command(): array {
        if (++$this->nesting > self::MAX_NESTING) {
            throw new limit_error('commands are nested too deeply');
        }
        $node = $this->parse_any_command();
        $this->nesting--;
        return $node;
    }

    /**
     * Parse one command (compound or simple).
     *
     * @return array
     * @throws shell_error
     */
    private function parse_any_command(): array {
        $t = $this->peek();
        $word = self::plain($t);
        if ($word === 'if') {
            $this->tok++;
            $branches = [];
            $cond = $this->parse_list(['then']);
            $this->expect_keyword('then');
            $body = $this->parse_list(['elif', 'else', 'fi']);
            $branches[] = [$cond, $body];
            $else = null;
            while ($this->is_keyword('elif')) {
                $this->tok++;
                $cond = $this->parse_list(['then']);
                $this->expect_keyword('then');
                $branches[] = [$cond, $this->parse_list(['elif', 'else', 'fi'])];
            }
            if ($this->is_keyword('else')) {
                $this->tok++;
                $else = $this->parse_list(['fi']);
            }
            $this->expect_keyword('fi');
            return $this->with_redirects(['type' => 'if', 'branches' => $branches, 'else' => $else]);
        }
        if ($word === 'for') {
            $this->tok++;
            $name = self::plain($this->peek());
            if ($name === null || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                throw new shell_error("syntax error near unexpected token '" . $this->token_text($this->peek()) . "'");
            }
            $this->tok++;
            $words = null;
            $this->skip_newlines();
            if ($this->is_keyword('in')) {
                $this->tok++;
                $words = [];
                while ($this->peek()['t'] === 'word') {
                    $words[] = $this->peek()['v'];
                    $this->tok++;
                }
            }
            if ($this->is_op(';')) {
                $this->tok++;
            }
            $this->expect_keyword('do');
            $body = $this->parse_list(['done']);
            $this->expect_keyword('done');
            return $this->with_redirects(['type' => 'for', 'var' => $name, 'words' => $words, 'body' => $body]);
        }
        if ($word === 'while' || $word === 'until') {
            $this->tok++;
            $cond = $this->parse_list(['do']);
            $this->expect_keyword('do');
            $body = $this->parse_list(['done']);
            $this->expect_keyword('done');
            return $this->with_redirects(['type' => 'while', 'until' => $word === 'until', 'cond' => $cond, 'body' => $body]);
        }
        if ($word === '{') {
            $this->tok++;
            $body = $this->parse_list(['}']);
            $this->expect_keyword('}');
            return $this->with_redirects(['type' => 'group', 'body' => $body]);
        }
        if ($t['t'] === 'op' && $t['v'] === '(') {
            $this->tok++;
            $body = $this->parse_list([')']);
            if (!$this->is_op(')')) {
                throw new shell_error("syntax error near unexpected token '" . $this->token_text($this->peek()) . "'");
            }
            $this->tok++;
            return $this->with_redirects(['type' => 'subshell', 'body' => $body]);
        }
        if ($word !== null && in_array($word, ['then', 'elif', 'else', 'fi', 'do', 'done', '}'], true)) {
            throw new shell_error("syntax error near unexpected token '" . $word . "'");
        }
        return $this->parse_simple();
    }

    /**
     * Attach trailing redirections to a compound command.
     *
     * @param array $node
     * @return array
     * @throws shell_error
     */
    private function with_redirects(array $node): array {
        $node['redirects'] = [];
        while ($this->peek()['t'] === 'op' && in_array($this->peek()['v'], self::REDIRECTS, true)) {
            $node['redirects'][] = $this->parse_redirect();
        }
        return $node;
    }

    /**
     * Parse one redirection.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_redirect(): array {
        $op = $this->peek()['v'];
        $this->tok++;
        if ($op === '2>&1' || $op === '>&2') {
            return ['op' => $op, 'target' => null];
        }
        $target = $this->peek();
        if ($target['t'] !== 'word') {
            throw new shell_error("syntax error near unexpected token '" . $this->token_text($target) . "'");
        }
        $this->tok++;
        return ['op' => $op, 'target' => $target['v']];
    }

    /**
     * Parse a simple command with assignments, arguments and redirections.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_simple(): array {
        $assigns = [];
        $words = [];
        $redirects = [];
        while (true) {
            $t = $this->peek();
            if ($t['t'] === 'op' && in_array($t['v'], self::REDIRECTS, true)) {
                $redirects[] = $this->parse_redirect();
                continue;
            }
            if ($t['t'] !== 'word') {
                break;
            }
            $first = $t['v'][0] ?? null;
            if (
                !$words && $first !== null && $first['k'] === 'lit' && !$first['q']
                    && preg_match('/^([A-Za-z_][A-Za-z0-9_]*)=/', $first['v'], $m)
            ) {
                $value = $t['v'];
                $value[0] = ['k' => 'lit', 'v' => substr($first['v'], strlen($m[0])), 'q' => false];
                $assigns[] = ['name' => $m[1], 'value' => $value];
                $this->tok++;
                continue;
            }
            $words[] = $t['v'];
            $this->tok++;
        }
        if (!$words && !$assigns && !$redirects) {
            throw new shell_error("syntax error near unexpected token '" . $this->token_text($this->peek()) . "'");
        }
        return ['type' => 'simple', 'assigns' => $assigns, 'words' => $words, 'redirects' => $redirects];
    }
}
