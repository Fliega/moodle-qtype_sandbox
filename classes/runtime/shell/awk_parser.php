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
 * Recursive-descent parser for awk programs.
 *
 * Expressions and statements are plain arrays whose first element names the node type; awk::evaluate() and
 * awk::execute() list them all.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class awk_parser {
    /** @var int Maximum nesting of expressions and statements. */
    private const MAX_NESTING = 200;

    /** @var array Tokens from the lexer. */
    private array $tokens;

    /** @var int Current token. */
    private int $pos = 0;

    /** @var int Current nesting. */
    private int $nesting = 0;

    /** @var bool Whether > is a redirection (inside print, outside parentheses). */
    private bool $redirects = false;

    /** @var array Parsed program. */
    private array $program = ['begin' => [], 'rules' => [], 'end' => [], 'functions' => []];

    /**
     * Parse a program.
     *
     * @param string $src
     * @return array Keys begin, rules, end (statements) and functions (name => [params, body]).
     * @throws shell_error On syntax errors.
     */
    public static function parse(string $src): array {
        $parser = new self();
        $parser->tokens = awk_lexer::tokens($src);
        $parser->skip_terminators();
        while ($parser->tokens[$parser->pos][0] !== 'eof') {
            $parser->parse_item();
            $parser->skip_terminators();
        }
        return $parser->program;
    }

    /**
     * Whether the current token has a type and value.
     *
     * @param string $type
     * @param string $value
     * @return bool
     */
    private function is(string $type, string $value): bool {
        return $this->tokens[$this->pos] === [$type, $value];
    }

    /**
     * Consume the current token if it is the given operator.
     *
     * @param string $op
     * @return bool
     */
    private function accept(string $op): bool {
        if ($this->is('op', $op)) {
            $this->pos++;
            return true;
        }
        return false;
    }

    /**
     * Require an operator.
     *
     * @param string $op
     * @return void
     * @throws shell_error
     */
    private function expect(string $op): void {
        if (!$this->accept($op)) {
            throw $this->unexpected();
        }
    }

    /**
     * Syntax error for the current token.
     *
     * @return shell_error
     */
    private function unexpected(): shell_error {
        [$type, $value] = $this->tokens[$this->pos];
        $shown = $type === 'eof' ? 'end of file' : ($value === "\n" ? 'newline' : (string)$value);
        return new shell_error('syntax error at or near ' . $shown, 1);
    }

    /**
     * Skip newlines.
     *
     * @return void
     */
    private function skip_newlines(): void {
        while ($this->is('op', "\n")) {
            $this->pos++;
        }
    }

    /**
     * Skip newlines and semicolons.
     *
     * @return void
     */
    private function skip_terminators(): void {
        while ($this->is('op', "\n") || $this->is('op', ';')) {
            $this->pos++;
        }
    }

    /**
     * Require a name token and return it.
     *
     * @return string
     * @throws shell_error
     */
    private function expect_name(): string {
        [$type, $value] = $this->tokens[$this->pos];
        if ($type !== 'name') {
            throw $this->unexpected();
        }
        $this->pos++;
        return $value;
    }

    /**
     * Parse a rule or function definition.
     *
     * @return void
     * @throws shell_error
     */
    private function parse_item(): void {
        if ($this->is('key', 'function')) {
            $this->pos++;
            [$type, $name] = $this->tokens[$this->pos++];
            if ($type !== 'name' && $type !== 'call') {
                $this->pos--;
                throw $this->unexpected();
            }
            $this->expect('(');
            $params = [];
            while (!$this->accept(')')) {
                $params[] = $this->expect_name();
                $this->accept(',');
                $this->skip_newlines();
            }
            $this->skip_newlines();
            $this->program['functions'][$name] = [$params, $this->parse_block()];
            return;
        }
        foreach (['BEGIN' => 'begin', 'END' => 'end'] as $keyword => $section) {
            if ($this->is('key', $keyword)) {
                $this->pos++;
                $this->program[$section][] = $this->parse_block();
                return;
            }
        }
        $pattern = $until = null;
        if (!$this->is('op', '{')) {
            $pattern = $this->parse_expression();
            if ($this->accept(',')) {
                $this->skip_newlines();
                $until = $this->parse_expression();
            }
        }
        $body = $this->is('op', '{') ? $this->parse_block() : ['print', [], null, null];
        $this->program['rules'][] = [$pattern, $until, $body];
    }

    /**
     * Parse a block in braces.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_block(): array {
        $this->expect('{');
        $statements = [];
        $this->skip_terminators();
        while (!$this->accept('}')) {
            $statements[] = $this->parse_statement();
            $this->skip_terminators();
        }
        return ['block', $statements];
    }

    /**
     * Parse the body of a control statement.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_body(): array {
        $this->skip_newlines();
        return $this->accept(';') ? ['block', []] : $this->parse_statement();
    }

    /**
     * Parse a statement, limiting the nesting.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_statement(): array {
        $this->enter();
        [$type, $value] = $this->tokens[$this->pos];
        if ($this->is('op', '{')) {
            $node = $this->parse_block();
        } else if ($type === 'key' && in_array($value, ['if', 'while', 'do', 'for'], true)) {
            $this->pos++;
            $node = $this->{'parse_' . $value}();
        } else {
            $node = $this->parse_simple();
            $this->end_simple();
        }
        $this->nesting--;
        return $node;
    }

    /**
     * Enter one level of nesting.
     *
     * @return void
     * @throws limit_error
     */
    private function enter(): void {
        if (++$this->nesting > self::MAX_NESTING) {
            throw new limit_error('awk program is nested too deeply');
        }
    }

    /**
     * Require the end of a simple statement.
     *
     * @return void
     * @throws shell_error
     */
    private function end_simple(): void {
        if ($this->accept(';') || $this->accept("\n") || $this->is('op', '}') || $this->tokens[$this->pos][0] === 'eof') {
            return;
        }
        throw $this->unexpected();
    }

    /**
     * Parse an if statement after its keyword.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_if(): array {
        $this->expect('(');
        $condition = $this->parse_expression();
        $this->expect(')');
        $then = $this->parse_body();
        $saved = $this->pos;
        $this->skip_terminators();
        if (!$this->is('key', 'else')) {
            $this->pos = $saved;
            return ['if', $condition, $then, null];
        }
        $this->pos++;
        return ['if', $condition, $then, $this->parse_body()];
    }

    /**
     * Parse a while statement after its keyword.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_while(): array {
        $this->expect('(');
        $condition = $this->parse_expression();
        $this->expect(')');
        return ['while', $condition, $this->parse_body()];
    }

    /**
     * Parse a do statement after its keyword.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_do(): array {
        $body = $this->parse_body();
        $this->skip_terminators();
        if (!$this->is('key', 'while')) {
            throw $this->unexpected();
        }
        $this->pos++;
        $this->expect('(');
        $condition = $this->parse_expression();
        $this->expect(')');
        return ['do', $body, $condition];
    }

    /**
     * Parse a for statement after its keyword.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_for(): array {
        $this->expect('(');
        $ahead = array_slice($this->tokens, $this->pos, 4);
        if (
            count($ahead) === 4 && $ahead[0][0] === 'name' && $ahead[1] === ['key', 'in'] && $ahead[2][0] === 'name'
                && $ahead[3] === ['op', ')']
        ) {
            $this->pos += 4;
            return ['forin', $ahead[0][1], $ahead[2][1], $this->parse_body()];
        }
        $first = $this->is('op', ';') ? null : $this->parse_simple();
        $this->expect(';');
        $this->skip_newlines();
        $condition = $this->is('op', ';') ? null : $this->parse_expression();
        $this->expect(';');
        $this->skip_newlines();
        $step = $this->is('op', ')') ? null : $this->parse_simple();
        $this->expect(')');
        return ['for', $first, $condition, $step, $this->parse_body()];
    }

    /**
     * Parse a statement without a body.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_simple(): array {
        [$type, $value] = $this->tokens[$this->pos];
        if ($type !== 'key' || $value === 'getline') {
            return ['expr', $this->parse_expression()];
        }
        $this->pos++;
        switch ($value) {
            case 'print':
            case 'printf':
                return $this->parse_print($value);
            case 'break':
            case 'continue':
            case 'next':
            case 'nextfile':
                return [$value];
            case 'exit':
            case 'return':
                return [$value, $this->at_end() ? null : $this->parse_expression()];
            case 'delete':
                $name = $this->expect_name();
                return ['delete', $name, $this->accept('[') ? $this->parse_list(']') : null];
        }
        $this->pos--;
        throw $this->unexpected();
    }

    /**
     * Whether a simple statement ends here.
     *
     * @return bool
     */
    private function at_end(): bool {
        [$type, $value] = $this->tokens[$this->pos];
        return $type === 'eof' || ($type === 'op' && in_array($value, [';', "\n", '}', '>', '>>', '|'], true));
    }

    /**
     * Parse the arguments and redirection of print and printf.
     *
     * @param string $kind
     * @return array
     * @throws shell_error
     */
    private function parse_print(string $kind): array {
        $args = [];
        $this->redirects = true;
        while (!$this->at_end()) {
            $args[] = $this->parse_expression();
            if (!$this->accept(',')) {
                break;
            }
            $this->skip_newlines();
        }
        $this->redirects = false;
        if (count($args) === 1 && $args[0][0] === 'group') {
            $args = $args[0][1];
        }
        if ($kind === 'printf' && !$args) {
            throw $this->unexpected();
        }
        foreach (['>', '>>', '|'] as $op) {
            if ($this->accept($op)) {
                $this->redirects = true;
                $target = $this->parse_concat();
                $this->redirects = false;
                return [$kind, $args, $op, $target];
            }
        }
        return [$kind, $args, null, null];
    }

    /**
     * Parse a comma-separated list up to a closing bracket.
     *
     * @param string $close
     * @return array
     * @throws shell_error
     */
    private function parse_list(string $close): array {
        $saved = $this->redirects;
        $this->redirects = false;
        $items = [];
        $this->skip_newlines();
        while (!$this->accept($close)) {
            $items[] = $this->parse_expression();
            $this->skip_newlines();
            if (!$this->accept(',') && !$this->is('op', $close)) {
                throw $this->unexpected();
            }
            $this->skip_newlines();
        }
        $this->redirects = $saved;
        return $items;
    }

    /**
     * Parse an expression: assignment or conditional.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_expression(): array {
        $this->enter();
        $left = $this->parse_or();
        if ($this->accept('?')) {
            $this->skip_newlines();
            $then = $this->parse_expression();
            $this->skip_newlines();
            $this->expect(':');
            $this->skip_newlines();
            $left = ['cond', $left, $then, $this->parse_expression()];
        } else if ($this->is_assignment()) {
            $op = $this->tokens[$this->pos++][1];
            $this->skip_newlines();
            $value = $this->parse_expression();
            // In "a && b = 1" or "!x = y" the assignment belongs to the last operand.
            $left = self::assign($left, $op, $value) ?? throw $this->unexpected();
        }
        $this->nesting--;
        return $left;
    }

    /**
     * Whether the current token is an assignment operator.
     *
     * @return bool
     */
    private function is_assignment(): bool {
        [$type, $value] = $this->tokens[$this->pos];
        return $type === 'op' && in_array($value, ['=', '+=', '-=', '*=', '/=', '%=', '^='], true);
    }

    /**
     * Attach an assignment to the rightmost operand that can be assigned to.
     *
     * @param array $left
     * @param string $op
     * @param array $value
     * @return array|null Null when nothing can be assigned to.
     */
    private static function assign(array $left, string $op, array $value): ?array {
        if (in_array($left[0], ['var', 'field', 'index'], true)) {
            return ['assign', $op, $left, $value];
        }
        if (in_array($left[0], ['and', 'or', 'not', 'binary', 'compare', 'match', 'concat'], true)) {
            $last = count($left) - 1;
            $right = self::assign($left[$last], $op, $value);
            if ($right !== null) {
                $left[$last] = $right;
                return $left;
            }
        }
        return null;
    }

    /**
     * Parse ||.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_or(): array {
        $left = $this->parse_and();
        while ($this->accept('||')) {
            $this->skip_newlines();
            $left = ['or', $left, $this->parse_and()];
        }
        return $left;
    }

    /**
     * Parse &&.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_and(): array {
        $left = $this->parse_in();
        while ($this->accept('&&')) {
            $this->skip_newlines();
            $left = ['and', $left, $this->parse_in()];
        }
        return $left;
    }

    /**
     * Parse array membership.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_in(): array {
        $left = $this->parse_match();
        while ($this->is('key', 'in')) {
            $this->pos++;
            $left = ['in', $left[0] === 'group' ? $left[1] : [$left], $this->expect_name()];
        }
        return $left;
    }

    /**
     * Parse ~ and !~.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_match(): array {
        $left = $this->parse_comparison();
        while ($this->is('op', '~') || $this->is('op', '!~')) {
            $negate = $this->tokens[$this->pos++][1] === '!~';
            $left = ['match', $negate, $left, $this->parse_comparison()];
        }
        return $left;
    }

    /**
     * Parse comparisons and "command" | getline.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_comparison(): array {
        $left = $this->parse_piped();
        [$type, $value] = $this->tokens[$this->pos];
        if (
            $type === 'op' && in_array($value, ['<', '<=', '==', '!=', '>', '>='], true)
                && !($value === '>' && $this->redirects)
        ) {
            $this->pos++;
            $left = ['compare', $value, $left, $this->parse_piped()];
        }
        return $left;
    }

    /**
     * Parse a concatenation, possibly piped into getline.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_piped(): array {
        $left = $this->parse_concat();
        while ($this->is('op', '|') && $this->tokens[$this->pos + 1] === ['key', 'getline']) {
            $this->pos += 2;
            $left = ['getline', 'command', $this->parse_target(), $left];
        }
        return $left;
    }

    /**
     * Parse an optional getline target.
     *
     * @return array|null
     * @throws shell_error
     */
    private function parse_target(): ?array {
        return $this->tokens[$this->pos][0] === 'name' || $this->is('op', '$') ? $this->parse_primary() : null;
    }

    /**
     * Parse concatenation.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_concat(): array {
        $left = $this->parse_additive();
        while (
            in_array($this->tokens[$this->pos][0], ['num', 'str', 'regex', 'name', 'call', 'builtin'], true)
                || $this->is('op', '$') || $this->is('op', '(') || $this->is('op', '!') || $this->is('op', '++')
                || $this->is('op', '--')
        ) {
            $left = ['concat', $left, $this->parse_additive()];
        }
        return $left;
    }

    /**
     * Parse + and -.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_additive(): array {
        $left = $this->parse_term();
        while ($this->is('op', '+') || $this->is('op', '-')) {
            $op = $this->tokens[$this->pos++][1];
            $left = ['binary', $op, $left, $this->parse_term()];
        }
        return $left;
    }

    /**
     * Parse *, / and %.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_term(): array {
        $left = $this->parse_unary();
        while ($this->is('op', '*') || $this->is('op', '/') || $this->is('op', '%')) {
            $op = $this->tokens[$this->pos++][1];
            $left = ['binary', $op, $left, $this->parse_unary()];
        }
        return $left;
    }

    /**
     * Parse !, unary minus and plus, and powers.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_unary(): array {
        foreach (['!' => 'not', '-' => 'negate', '+' => 'number'] as $op => $kind) {
            if ($this->accept($op)) {
                $this->enter();
                $operand = $this->parse_unary();
                $this->nesting--;
                return [$kind, $operand];
            }
        }
        $base = $this->parse_postfix();
        // Powers bind tighter than a sign on the left, and group from the right.
        return $this->accept('^') ? ['binary', '^', $base, $this->parse_unary()] : $base;
    }

    /**
     * Parse ++ and -- on both sides of a variable.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_postfix(): array {
        foreach (['++' => 1.0, '--' => -1.0] as $op => $delta) {
            if ($this->accept($op)) {
                $target = $this->parse_primary();
                if (!in_array($target[0], ['var', 'field', 'index'], true)) {
                    throw $this->unexpected();
                }
                return ['pre', $delta, $target];
            }
        }
        $node = $this->parse_primary();
        if (in_array($node[0], ['var', 'field', 'index'], true)) {
            foreach (['++' => 1.0, '--' => -1.0] as $op => $delta) {
                if ($this->accept($op)) {
                    return ['post', $delta, $node];
                }
            }
        }
        return $node;
    }

    /**
     * Parse a literal, variable, field, call or parenthesised expression.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_primary(): array {
        [$type, $value] = $this->tokens[$this->pos++];
        switch ($type) {
            case 'num':
            case 'str':
                return ['const', $value];
            case 'regex':
                return ['regex', new regex($value, regex::EXTENDED | regex::AWKCLASS)];
            case 'name':
                return $this->accept('[') ? ['index', $value, $this->parse_list(']')] : ['var', $value];
            case 'call':
                $this->expect('(');
                return ['call', $value, $this->parse_list(')')];
            case 'builtin':
                if ($value === 'length' && !$this->is('op', '(')) {
                    return ['builtin', $value, []];
                }
                $this->expect('(');
                return ['builtin', $value, $this->parse_list(')')];
        }
        if ($type === 'key' && $value === 'getline') {
            $target = $this->parse_target();
            return $this->accept('<') ? ['getline', 'file', $target, $this->parse_postfix()] : ['getline', 'input', $target, null];
        }
        if ($type === 'op' && $value === '$') {
            $this->enter();
            foreach (['++' => 1.0, '--' => -1.0] as $op => $delta) {
                if ($this->accept($op)) {
                    $this->nesting--;
                    $target = $this->parse_primary();
                    if (!in_array($target[0], ['var', 'field', 'index'], true)) {
                        throw $this->unexpected();
                    }
                    return ['field', ['pre', $delta, $target]];
                }
            }
            $index = $this->accept('-') ? ['negate', $this->parse_primary()] : $this->parse_primary();
            $this->nesting--;
            return ['field', $index];
        }
        if ($type === 'op' && $value === '(') {
            $items = $this->parse_list(')');
            if ($items) {
                // The grouping node keeps "(a) = 1" and "(x, y) in array" apart from their unparenthesised forms.
                return count($items) === 1 ? ['paren', $items[0]] : ['group', $items];
            }
        }
        $this->pos--;
        throw $this->unexpected();
    }
}
