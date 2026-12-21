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
 * Lexer and recursive-descent parser for jq programs.
 *
 * The syntax tree is made of plain arrays whose first element names the node; jq::evaluate() lists them all.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class jq_parser {
    /** @var int Maximum nesting. */
    private const MAX_NESTING = 200;

    /** @var string[] Reserved words. */
    private const KEYWORDS = ['def', 'if', 'then', 'elif', 'else', 'end', 'as', 'reduce', 'foreach', 'try', 'catch', 'label',
        'and', 'or', 'import', 'include', '__loc__'];

    /** @var array Tokens as [type, value]. */
    private array $tokens;

    /** @var int Current token. */
    private int $pos = 0;

    /** @var int Current nesting. */
    private int $nesting = 0;

    /**
     * Create a parser.
     *
     * @param array $tokens
     */
    private function __construct(array $tokens) {
        $this->tokens = $tokens;
    }

    /**
     * Parse a program.
     *
     * @param string $src
     * @return array
     * @throws shell_error On syntax errors.
     */
    public static function parse(string $src): array {
        $pos = 0;
        return self::parse_tokens(self::lex($src, $pos, false));
    }

    /**
     * Parse the function definitions of a library.
     *
     * @param string $src
     * @return array List of [name, params, body].
     */
    public static function parse_definitions(string $src): array {
        $pos = 0;
        $parser = new self(self::lex($src, $pos, false));
        $definitions = [];
        while ($parser->accept('key', 'def')) {
            $definitions[] = $parser->parse_definition();
        }
        return $definitions;
    }

    /**
     * Parse a complete token list.
     *
     * @param array $tokens
     * @return array
     * @throws shell_error
     */
    private static function parse_tokens(array $tokens): array {
        $parser = new self($tokens);
        if ($parser->tokens[0][0] === 'eof') {
            return ['identity'];
        }
        $node = $parser->parse_pipe();
        if ($parser->tokens[$parser->pos][0] !== 'eof') {
            throw $parser->unexpected();
        }
        return $node;
    }

    /**
     * Split source text into tokens.
     *
     * @param string $src
     * @param int $pos Offset to start at; updated to the end.
     * @param bool $nested Whether to stop at the parenthesis that closes a string interpolation.
     * @return array
     * @throws shell_error
     */
    private static function lex(string $src, int &$pos, bool $nested): array {
        $tokens = [];
        $depth = 0;
        $patterns = [
            'num' => '(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?',
            'field' => '\.[A-Za-z_]\w*',
            'var' => '\$(?:__loc__|[A-Za-z_]\w*)',
            'format' => '@[A-Za-z0-9]+',
            'word' => '[A-Za-z_]\w*(?:::[A-Za-z_]\w*)*',
            'op' => '\?\/\/|\/\/=|\|=|\+=|-=|\*=|\/=|%=|==|!=|<=|>=|\/\/|\.\.|[.\[\](){}|,:;=<>+\-*\/%?]',
        ];
        while (true) {
            $pos += preg_match('/\G(?:[ \t\r\n]+|#[^\n]*)+/', $src, $m, 0, $pos) ? strlen($m[0]) : 0;
            if ($pos >= strlen($src)) {
                break;
            }
            if ($src[$pos] === '"') {
                $pos++;
                $tokens[] = ['string', self::lex_string($src, $pos)];
                continue;
            }
            $found = false;
            foreach ($patterns as $type => $pattern) {
                if (preg_match('/\G(?:' . $pattern . ')/', $src, $m, 0, $pos)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                throw new shell_error('syntax error, unexpected INVALID_CHARACTER', 3);
            }
            if ($nested && $type === 'op') {
                $depth += ['(' => 1, ')' => -1][$m[0]] ?? 0;
                if ($depth < 0) {
                    $pos++;
                    $tokens[] = ['eof', ''];
                    return $tokens;
                }
            }
            $pos += strlen($m[0]);
            $value = $m[0];
            if ($type === 'word' && in_array($value, self::KEYWORDS, true)) {
                $type = 'key';
            }
            $tokens[] = [$type, $type === 'field' || $type === 'var' ? substr($value, 1) : $value];
        }
        if ($nested) {
            throw new shell_error('syntax error, unterminated string interpolation', 3);
        }
        $tokens[] = ['eof', ''];
        return $tokens;
    }

    /**
     * Read the inside of a string literal.
     *
     * @param string $src
     * @param int $pos Offset after the opening quote; updated to the end.
     * @return array List of texts and interpolated nodes.
     * @throws shell_error
     */
    private static function lex_string(string $src, int &$pos): array {
        $parts = [];
        $text = '';
        while ($pos < strlen($src)) {
            if (preg_match('/\G[^"\\\\]+/', $src, $m, 0, $pos)) {
                $text .= $m[0];
                $pos += strlen($m[0]);
                continue;
            }
            if ($src[$pos] === '"') {
                $pos++;
                if ($text !== '' || !$parts) {
                    $parts[] = $text;
                }
                return $parts;
            }
            if (($src[$pos + 1] ?? '') === '(') {
                $pos += 2;
                if ($text !== '') {
                    $parts[] = $text;
                    $text = '';
                }
                $parts[] = self::parse_tokens(self::lex($src, $pos, true));
                continue;
            }
            if (!preg_match('/\G(?:\\\\u[0-9a-fA-F]{4})+|\G\\\\["\\\\\/bfnrt]/', $src, $m, 0, $pos)) {
                throw new shell_error('syntax error, invalid escape in string literal', 3);
            }
            $text .= json_decode('"' . $m[0] . '"') ?? "\u{FFFD}";
            $pos += strlen($m[0]);
        }
        throw new shell_error('syntax error, unterminated string literal', 3);
    }

    /**
     * Consume the current token if it matches.
     *
     * @param string $type
     * @param string $value
     * @return bool
     */
    private function accept(string $type, string $value): bool {
        if ($this->tokens[$this->pos] === [$type, $value]) {
            $this->pos++;
            return true;
        }
        return false;
    }

    /**
     * Require a token.
     *
     * @param string $type
     * @param string $value
     * @return void
     * @throws shell_error
     */
    private function expect(string $type, string $value): void {
        if (!$this->accept($type, $value)) {
            throw $this->unexpected();
        }
    }

    /**
     * Consume a token of a type and return its value.
     *
     * @param string $type
     * @return mixed
     * @throws shell_error
     */
    private function take(string $type): mixed {
        [$found, $value] = $this->tokens[$this->pos];
        if ($found !== $type) {
            throw $this->unexpected();
        }
        $this->pos++;
        return $value;
    }

    /**
     * Syntax error for the current token.
     *
     * @return shell_error
     */
    private function unexpected(): shell_error {
        [$type, $value] = $this->tokens[$this->pos];
        $shown = $type === 'eof' ? 'end of program' : (is_array($value) ? 'string' : $value);
        return new shell_error('error: syntax error, unexpected ' . $shown, 3);
    }

    /**
     * Whether the current token is one of some operators.
     *
     * @param string[] $ops
     * @return string|null The operator.
     */
    private function peek_op(array $ops): ?string {
        [$type, $value] = $this->tokens[$this->pos];
        return $type === 'op' && in_array($value, $ops, true) ? $value : null;
    }

    /**
     * Parse a pipeline, including definitions, bindings and labels.
     *
     * @param bool $comma Whether a comma belongs to the expression.
     * @return array
     * @throws shell_error
     */
    private function parse_pipe(bool $comma = true): array {
        if (++$this->nesting > self::MAX_NESTING) {
            throw new limit_error('jq program is nested too deeply');
        }
        if ($this->accept('key', 'def')) {
            $definition = $this->parse_definition();
            $node = ['def', $definition, $this->parse_pipe($comma)];
        } else if ($this->accept('key', 'label')) {
            $name = $this->take('var');
            $this->expect('op', '|');
            $node = ['label', $name, $this->parse_pipe($comma)];
        } else {
            $node = $comma ? $this->parse_comma() : $this->parse_binary(0);
            if ($this->accept('op', '|')) {
                $node = ['pipe', $node, $this->parse_pipe($comma)];
            }
        }
        $this->nesting--;
        return $node;
    }

    /**
     * Parse a function definition after its keyword.
     *
     * @return array [name, params, body]; value parameters start with $.
     * @throws shell_error
     */
    private function parse_definition(): array {
        $name = $this->take('word');
        $params = [];
        if ($this->accept('op', '(')) {
            do {
                $isvalue = $this->tokens[$this->pos][0] === 'var';
                $params[] = ($isvalue ? '$' : '') . $this->take($isvalue ? 'var' : 'word');
            } while ($this->accept('op', ';'));
            $this->expect('op', ')');
        }
        $this->expect('op', ':');
        $body = $this->parse_pipe();
        $this->expect('op', ';');
        return [$name, $params, $body];
    }

    /**
     * Parse expressions separated by commas.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_comma(): array {
        $node = $this->parse_binary(0);
        while ($this->accept('op', ',')) {
            $node = ['comma', $node, $this->parse_binary(0)];
        }
        return $node;
    }

    /**
     * Parse binary operators by precedence.
     *
     * @param int $level
     * @return array
     * @throws shell_error
     */
    private function parse_binary(int $level): array {
        switch ($level) {
            case 0:
                $left = $this->parse_binary(1);
                return $this->accept('op', '//') ? ['alternative', $left, $this->parse_binary(0)] : $left;
            case 1:
                $left = $this->parse_binary(2);
                $op = $this->peek_op(['=', '|=', '+=', '-=', '*=', '/=', '%=', '//=']);
                if ($op === null) {
                    return $left;
                }
                $this->pos++;
                return ['update', $op, $left, $this->parse_binary(0)];
            case 2:
            case 3:
                $word = $level === 2 ? 'or' : 'and';
                $left = $this->parse_binary($level + 1);
                while ($this->accept('key', $word)) {
                    $left = [$word, $left, $this->parse_binary($level + 1)];
                }
                return $left;
            case 4:
                $left = $this->parse_binary(5);
                $op = $this->peek_op(['==', '!=', '<', '<=', '>', '>=']);
                if ($op !== null) {
                    $this->pos++;
                    $left = ['binary', $op, $left, $this->parse_binary(5)];
                }
                return $left;
            case 5:
            case 6:
                $left = $this->parse_binary($level + 1);
                while (($op = $this->peek_op($level === 5 ? ['+', '-'] : ['*', '/', '%'])) !== null) {
                    $this->pos++;
                    $left = ['binary', $op, $left, $this->parse_binary($level + 1)];
                }
                return $left;
        }
        return $this->accept('op', '-') ? ['negate', $this->parse_postfix()] : $this->parse_postfix();
    }

    /**
     * Parse a term with its suffixes and an optional variable binding.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_postfix(): array {
        $node = $this->parse_suffixes($this->parse_term());
        if ($this->accept('key', 'as')) {
            $pattern = $this->parse_pattern();
            $this->expect('op', '|');
            return ['bind', $node, $pattern, $this->parse_pipe()];
        }
        return $node;
    }

    /**
     * Parse field access, indexing, iteration and ? after a term.
     *
     * @param array $node
     * @return array
     * @throws shell_error
     */
    private function parse_suffixes(array $node): array {
        while (true) {
            [$type, $value] = $this->tokens[$this->pos];
            if ($type === 'field') {
                $this->pos++;
                $node = ['index', $node, ['literal', $value]];
            } else if ($this->accept('op', '?')) {
                $node = ['try', $node, null];
            } else if ($this->accept('op', '[')) {
                $node = $this->parse_brackets($node);
            } else if ($type === 'op' && $value === '.' && in_array($this->tokens[$this->pos + 1], [['op', '[']], true)) {
                $this->pos++;
            } else if ($type === 'op' && $value === '.' && $this->tokens[$this->pos + 1][0] === 'string') {
                $this->pos++;
                $node = ['index', $node, ['string', null, $this->take('string')]];
            } else {
                return $node;
            }
        }
    }

    /**
     * Parse the inside of brackets after a term.
     *
     * @param array $node
     * @return array
     * @throws shell_error
     */
    private function parse_brackets(array $node): array {
        if ($this->accept('op', ']')) {
            return ['iterate', $node];
        }
        $from = null;
        if (!$this->accept('op', ':')) {
            $from = $this->parse_pipe();
            if ($this->accept('op', ']')) {
                return ['index', $node, $from];
            }
            $this->expect('op', ':');
        }
        $to = $this->accept('op', ']') ? null : $this->parse_pipe();
        if ($to !== null) {
            $this->expect('op', ']');
        } else if ($from === null) {
            throw $this->unexpected();
        }
        return ['slice', $node, $from, $to];
    }

    /**
     * Parse a term.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_term(): array {
        [$type, $value] = $this->tokens[$this->pos++];
        switch ($type) {
            case 'num':
                $number = (float)$value;
                return ['literal', $number == floor($number) && abs($number) < 1e15 ? (int)$number : $number];
            case 'string':
                return ['string', null, $value];
            case 'format':
                if ($this->tokens[$this->pos][0] === 'string') {
                    return ['string', substr($value, 1), $this->take('string')];
                }
                return ['format', substr($value, 1)];
            case 'field':
                return ['index', ['identity'], ['literal', $value]];
            case 'var':
                return ['var', $value];
            case 'word':
                return $this->parse_call($value);
            case 'key':
                return $this->parse_keyword($value);
        }
        if ($type === 'op') {
            switch ($value) {
                case '.':
                    if ($this->tokens[$this->pos][0] === 'string') {
                        return ['index', ['identity'], ['string', null, $this->take('string')]];
                    }
                    return ['identity'];
                case '..':
                    return ['call', 'recurse', []];
                case '(':
                    $node = $this->parse_pipe();
                    $this->expect('op', ')');
                    return $node;
                case '[':
                    if ($this->accept('op', ']')) {
                        return ['array', null];
                    }
                    $node = ['array', $this->parse_pipe()];
                    $this->expect('op', ']');
                    return $node;
                case '{':
                    return $this->parse_object();
            }
        }
        $this->pos--;
        throw $this->unexpected();
    }

    /**
     * Parse a function call or a constant.
     *
     * @param string $name
     * @return array
     * @throws shell_error
     */
    private function parse_call(string $name): array {
        if ($name === 'break') {
            return ['break', $this->take('var')];
        }
        $constants = ['null' => null, 'true' => true, 'false' => false];
        if (array_key_exists($name, $constants)) {
            return ['literal', $constants[$name]];
        }
        $args = [];
        if ($this->accept('op', '(')) {
            do {
                $args[] = $this->parse_pipe();
            } while ($this->accept('op', ';'));
            $this->expect('op', ')');
        }
        return ['call', $name, $args];
    }

    /**
     * Parse if, try, reduce and foreach after the keyword.
     *
     * @param string $word
     * @return array
     * @throws shell_error
     */
    private function parse_keyword(string $word): array {
        switch ($word) {
            case 'if':
                $condition = $this->parse_pipe();
                $this->expect('key', 'then');
                $then = $this->parse_pipe();
                $else = null;
                if ($this->accept('key', 'elif')) {
                    return ['if', $condition, $then, $this->parse_keyword('if')];
                }
                if ($this->accept('key', 'else')) {
                    $else = $this->parse_pipe();
                }
                $this->expect('key', 'end');
                return ['if', $condition, $then, $else];
            case 'try':
                $body = $this->parse_suffixes($this->parse_term());
                return ['try', $body, $this->accept('key', 'catch') ? $this->parse_suffixes($this->parse_term()) : null];
            case 'reduce':
            case 'foreach':
                $source = $this->parse_suffixes($this->parse_term());
                $this->expect('key', 'as');
                $pattern = $this->parse_pattern();
                $this->expect('op', '(');
                $parts = [$this->parse_pipe()];
                while ($this->accept('op', ';')) {
                    $parts[] = $this->parse_pipe();
                }
                $this->expect('op', ')');
                if (count($parts) !== 2 && ($word === 'reduce' || count($parts) !== 3)) {
                    throw $this->unexpected();
                }
                return [$word, $source, $pattern, $parts[0], $parts[1], $parts[2] ?? null];
        }
        $this->pos--;
        throw $this->unexpected();
    }

    /**
     * Parse a destructuring pattern.
     *
     * @return array ["var", name], ["array", patterns] or ["object", list of [key node, variable or null, pattern or null]].
     * @throws shell_error
     */
    private function parse_pattern(): array {
        if ($this->tokens[$this->pos][0] === 'var') {
            return ['var', $this->take('var')];
        }
        $items = [];
        if ($this->accept('op', '[')) {
            do {
                $items[] = $this->parse_pattern();
            } while ($this->accept('op', ','));
            $this->expect('op', ']');
            return ['array', $items];
        }
        $this->expect('op', '{');
        do {
            [$type, $value] = $this->tokens[$this->pos];
            $variable = null;
            if ($type === 'var') {
                $this->pos++;
                $variable = $value;
                $key = ['literal', $value];
            } else {
                $key = $this->parse_key();
            }
            $items[] = [$key, $variable, $this->accept('op', ':') ? $this->parse_pattern() : null];
        } while ($this->accept('op', ','));
        $this->expect('op', '}');
        return ['object', $items];
    }

    /**
     * Parse an object key.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_key(): array {
        [$type, $value] = $this->tokens[$this->pos];
        if ($type === 'word' || $type === 'key') {
            $this->pos++;
            return ['literal', $value];
        }
        if ($type === 'string') {
            $this->pos++;
            return ['string', null, $value];
        }
        $this->expect('op', '(');
        $node = $this->parse_pipe();
        $this->expect('op', ')');
        return $node;
    }

    /**
     * Parse an object construction after the opening brace.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_object(): array {
        $items = [];
        while (!$this->accept('op', '}')) {
            [$type, $value] = $this->tokens[$this->pos];
            if ($type === 'var') {
                $this->pos++;
                $items[] = [['literal', $value], ['var', $value]];
            } else {
                $key = $this->parse_key();
                $items[] = [$key, $this->accept('op', ':') ? $this->parse_object_value() : ['index', ['identity'], $key]];
            }
            if (!$this->accept('op', ',') && $this->peek_op(['}']) === null) {
                throw $this->unexpected();
            }
        }
        return ['object', $items];
    }

    /**
     * Parse an object value: terms joined by | without parentheses.
     *
     * @return array
     * @throws shell_error
     */
    private function parse_object_value(): array {
        return $this->parse_pipe(false);
    }
}
