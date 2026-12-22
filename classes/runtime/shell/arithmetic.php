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
 * Integer arithmetic for $((...)): the C operators, assignments and variables, on 64-bit integers that wrap around.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class arithmetic {
    /** @var array<int, string[]> Left-associative binary operators by precedence level, lowest first. */
    private const LEVELS = [
        ['||'], ['&&'], ['|'], ['^'], ['&'], ['==', '!='], ['<', '<=', '>', '>='], ['<<', '>>'], ['+', '-'], ['*', '/', '%'],
    ];

    /** @var string[] Assignment operators. */
    private const ASSIGNMENTS = ['=', '+=', '-=', '*=', '/=', '%=', '<<=', '>>=', '&=', '^=', '|='];

    /** @var int Largest number of nested parentheses and prefix operators. */
    private const MAX_DEPTH = 100;

    /** @var string[] Tokens of the expression. */
    private array $tokens;

    /** @var int Position of the next token. */
    private int $pos = 0;

    /** @var int Above zero while an operand is parsed whose value is not needed, as in 0 && x++. */
    private int $skipping = 0;

    /** @var int Current nesting. */
    private int $depth = 0;

    /**
     * Prepare an expression.
     *
     * @param string $expression Text in which $-expansions were already replaced.
     * @param \Closure $get Returns the text of a variable.
     * @param \Closure $set Sets a variable to a text.
     * @throws expansion_error When the text contains something that is not an expression.
     */
    private function __construct(
        /** @var string The expression, for error messages. */
        private readonly string $expression,
        /** @var \Closure Returns the text of a variable. */
        private readonly \Closure $get,
        /** @var \Closure Sets a variable to a text. */
        private readonly \Closure $set
    ) {
        $pattern = '/\G\s*(0[xX][0-9a-fA-F]+|\d+(?![a-zA-Z_])|[A-Za-z_][A-Za-z0-9_]*|<<=|>>=|\*\*|\+\+|--|<<|>>|&&|\|\|'
            . '|[-+*\/%&^|=!<>]=|[-+*\/%&^|=!<>~()?:,])/';
        $tokens = [];
        $offset = 0;
        while (preg_match($pattern, $expression, $m, 0, $offset)) {
            $tokens[] = $m[1];
            $offset += strlen($m[0]);
        }
        if (trim(substr($expression, $offset)) !== '') {
            throw new expansion_error($expression . ': syntax error in expression');
        }
        $this->tokens = $tokens;
    }

    /**
     * Evaluate an expression.
     *
     * @param string $expression
     * @param \Closure $get Returns the text of a variable.
     * @param \Closure $set Sets a variable to a text.
     * @return int
     * @throws expansion_error When the expression is invalid.
     */
    public static function evaluate(string $expression, \Closure $get, \Closure $set): int {
        $self = new self($expression, $get, $set);
        if (!$self->tokens) {
            return 0;
        }
        $value = $self->sequence();
        if ($self->pos < count($self->tokens)) {
            throw $self->error();
        }
        return $value;
    }

    /**
     * A syntax error.
     *
     * @return expansion_error
     */
    private function error(): expansion_error {
        return new expansion_error($this->expression . ': syntax error in expression');
    }

    /**
     * Consume a token when it is the next one.
     *
     * @param string $token
     * @return bool
     */
    private function accept(string $token): bool {
        if (($this->tokens[$this->pos] ?? null) !== $token) {
            return false;
        }
        $this->pos++;
        return true;
    }

    /**
     * Expressions separated by commas.
     *
     * @return int Value of the last one.
     */
    private function sequence(): int {
        do {
            $value = $this->assignment();
        } while ($this->accept(','));
        return $value;
    }

    /**
     * An assignment or a conditional expression.
     *
     * @return int
     */
    private function assignment(): int {
        $name = $this->tokens[$this->pos] ?? '';
        $op = $this->tokens[$this->pos + 1] ?? '';
        if (!self::is_name($name) || !in_array($op, self::ASSIGNMENTS, true)) {
            return $this->conditional();
        }
        $this->pos += 2;
        $value = $this->assignment();
        if ($op !== '=') {
            $value = $this->apply(substr($op, 0, -1), $this->read($name), $value);
        }
        return $this->write($name, $value);
    }

    /**
     * A condition with its two alternatives, or a plain binary expression.
     *
     * @return int
     */
    private function conditional(): int {
        $condition = $this->binary(0);
        if (!$this->accept('?')) {
            return $condition;
        }
        $yes = $this->operand($condition === 0, fn(): int => $this->assignment());
        if (!$this->accept(':')) {
            throw $this->error();
        }
        $no = $this->operand($condition !== 0, fn(): int => $this->conditional());
        return $condition !== 0 ? $yes : $no;
    }

    /**
     * Parse an operand, without its side effects when its value is not needed.
     *
     * @param bool $skip
     * @param \Closure $parse
     * @return int
     */
    private function operand(bool $skip, \Closure $parse): int {
        $this->skipping += $skip ? 1 : 0;
        $value = $parse();
        $this->skipping -= $skip ? 1 : 0;
        return $value;
    }

    /**
     * Binary operators of one precedence level.
     *
     * @param int $level
     * @return int
     */
    private function binary(int $level): int {
        if ($level === count(self::LEVELS)) {
            return $this->power();
        }
        $left = $this->binary($level + 1);
        while (in_array($op = $this->tokens[$this->pos] ?? '', self::LEVELS[$level], true)) {
            $this->pos++;
            $skip = ($op === '&&' && $left === 0) || ($op === '||' && $left !== 0);
            $right = $this->operand($skip, fn(): int => $this->binary($level + 1));
            $left = $this->apply($op, $left, $right);
        }
        return $left;
    }

    /**
     * The power operator, which is right-associative.
     *
     * @return int
     */
    private function power(): int {
        $base = $this->unary();
        if (!$this->accept('**')) {
            return $base;
        }
        $exponent = $this->power();
        if ($exponent < 0) {
            throw new expansion_error($this->expression . ': exponent less than 0');
        }
        $result = 1;
        while ($exponent > 0) {
            $result = $exponent & 1 ? self::multiply($result, $base) : $result;
            $base = self::multiply($base, $base);
            $exponent >>= 1;
        }
        return $result;
    }

    /**
     * Prefix operators, numbers, variables and parentheses.
     *
     * @return int
     */
    private function unary(): int {
        if (++$this->depth > self::MAX_DEPTH) {
            throw new expansion_error($this->expression . ': expression recursion level exceeded');
        }
        try {
            $token = $this->tokens[$this->pos++]
                ?? throw new expansion_error($this->expression . ': syntax error: operand expected');
            $next = $this->tokens[$this->pos] ?? '';
            if (($token === '++' || $token === '--') && self::is_name($next)) {
                $this->pos++;
                return $this->write($next, $this->apply($token[0], $this->read($next), 1));
            }
            switch ($token) {
                case '-':
                case '--':
                    $value = $this->unary();
                    return $token === '-' ? self::subtract(0, $value) : $value;
                case '+':
                case '++':
                    return $this->unary();
                case '!':
                    return $this->unary() === 0 ? 1 : 0;
                case '~':
                    return ~$this->unary();
                case '(':
                    $value = $this->sequence();
                    return $this->accept(')') ? $value : throw $this->error();
            }
            return $this->primary($token);
        } finally {
            $this->depth--;
        }
    }

    /**
     * A number, or a variable with an optional ++ or -- behind it.
     *
     * @param string $token
     * @return int
     */
    private function primary(string $token): int {
        if (ctype_digit($token[0])) {
            return self::number($token) ?? throw new expansion_error($token . ': value too great for base');
        }
        if (!self::is_name($token)) {
            throw $this->error();
        }
        $value = $this->read($token);
        if ($this->accept('++')) {
            $this->write($token, $this->apply('+', $value, 1));
        } else if ($this->accept('--')) {
            $this->write($token, $this->apply('-', $value, 1));
        }
        return $value;
    }

    /**
     * Whether a token is a variable name.
     *
     * @param string $token
     * @return bool
     */
    private static function is_name(string $token): bool {
        return (bool)preg_match('/^[A-Za-z_]/', $token);
    }

    /**
     * Value of a decimal, octal or hexadecimal number.
     *
     * @param string $text
     * @return int|null Null when a digit does not fit the base.
     */
    public static function number(string $text): ?int {
        if (preg_match('/^0[xX]([0-9a-fA-F]+)$/D', $text, $m)) {
            return (int)hexdec(substr($m[1], -15));
        }
        if (strlen($text) > 1 && $text[0] === '0') {
            return preg_match('/^[0-7]+$/D', $text) ? (int)octdec(substr($text, -20)) : null;
        }
        return (int)$text;
    }

    /**
     * Number stored in a variable. A text that is not a number counts as 0.
     *
     * @param string $name
     * @return int
     */
    private function read(string $name): int {
        $text = trim(($this->get)($name));
        if (!preg_match('/^([-+]?)(0[xX][0-9a-fA-F]+|\d+)$/D', $text, $m)) {
            return 0;
        }
        $value = self::number($m[2]) ?? throw new expansion_error($text . ': value too great for base');
        return $m[1] === '-' ? self::subtract(0, $value) : $value;
    }

    /**
     * Assign to a variable unless the operand is skipped.
     *
     * @param string $name
     * @param int $value
     * @return int The value.
     */
    private function write(string $name, int $value): int {
        if ($this->skipping === 0) {
            ($this->set)($name, (string)$value);
        }
        return $value;
    }

    /**
     * Apply a binary operator.
     *
     * @param string $op
     * @param int $a
     * @param int $b
     * @return int
     * @throws expansion_error On division by zero.
     */
    private function apply(string $op, int $a, int $b): int {
        if ($op === '/' || $op === '%') {
            if ($b === 0) {
                return $this->skipping > 0 ? 0 : throw new expansion_error($this->expression . ': division by 0');
            }
            // The one quotient that does not fit: the smallest integer divided by -1.
            if ($b === -1) {
                return $op === '/' ? self::subtract(0, $a) : 0;
            }
        }
        return match ($op) {
            '||' => ($a !== 0 || $b !== 0) ? 1 : 0,
            '&&' => ($a !== 0 && $b !== 0) ? 1 : 0,
            '|' => $a | $b,
            '^' => $a ^ $b,
            '&' => $a & $b,
            '==' => $a === $b ? 1 : 0,
            '!=' => $a !== $b ? 1 : 0,
            '<' => $a < $b ? 1 : 0,
            '<=' => $a <= $b ? 1 : 0,
            '>' => $a > $b ? 1 : 0,
            '>=' => $a >= $b ? 1 : 0,
            '<<' => $a << ($b & 63),
            '>>' => $a >> ($b & 63),
            '+' => self::add($a, $b),
            '-' => self::subtract($a, $b),
            '*' => self::multiply($a, $b),
            '/' => intdiv($a, $b),
            '%' => $a % $b,
        };
    }

    /**
     * Add with 64-bit wrap-around, where PHP would switch to a float.
     *
     * @param int $a
     * @param int $b
     * @return int
     */
    private static function add(int $a, int $b): int {
        $sum = $a + $b;
        if (is_int($sum)) {
            return $sum;
        }
        // Moving both operands by 2^63 changes the sum by 2^64, which is the wrapped result.
        return $a > 0 ? ($a + PHP_INT_MIN) + ($b + PHP_INT_MIN) : ($a + PHP_INT_MAX + 1) + ($b + PHP_INT_MAX + 1);
    }

    /**
     * Subtract with 64-bit wrap-around.
     *
     * @param int $a
     * @param int $b
     * @return int
     */
    private static function subtract(int $a, int $b): int {
        return self::add(self::add($a, ~$b), 1);
    }

    /**
     * Multiply with 64-bit wrap-around.
     *
     * @param int $a
     * @param int $b
     * @return int
     */
    private static function multiply(int $a, int $b): int {
        $product = $a * $b;
        if (is_int($product)) {
            return $product;
        }
        $result = 0;
        for ($bit = 0; $bit < 64; $bit++) {
            if (($b >> $bit) & 1) {
                $result = self::add($result, $a << $bit);
            }
        }
        return $result;
    }
}
