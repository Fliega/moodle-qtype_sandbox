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

namespace qtype_sandbox\local;

/**
 * Random variables of a question.
 *
 * Definitions have one variable per line: "n = 3..5" (whole numbers), "rate = 0.5..1.5" (one decimal) or
 * "city = Berlin|Wien". The placeholder {{name}} is replaced everywhere in the question. The values depend only on the
 * variant of the question, so the reference results of a variant are shared by all students who get it.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class variables {
    /** @var int Largest number of variants of a question. */
    public const MAX_VARIANTS = 100;

    /** @var int Largest number of variables. */
    private const MAX_VARIABLES = 50;

    /** @var int Largest number of values of one variable. */
    private const MAX_VALUES = 1000000;

    /** @var string A number in a range. */
    private const NUMBER = '-?\d{1,9}(?:\.\d{1,6})?';

    /**
     * Parse definitions.
     *
     * @param string $text
     * @return array [definitions by name, list of error strings with line numbers]. A definition has count and either
     *     choices or min, step and decimals.
     */
    public static function parse(string $text): array {
        $definitions = [];
        $errors = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $number => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $a = (object)['line' => $number + 1, 'text' => $line];
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]{0,63})\s*=\s*(.+)$/s', $line, $match)) {
                $errors[] = get_string('variablesyntax', 'qtype_sandbox', $a);
                continue;
            }
            if (isset($definitions[$match[1]])) {
                $errors[] = get_string('variableduplicate', 'qtype_sandbox', $a);
                continue;
            }
            $definition = self::parse_values($match[2]);
            if ($definition === null) {
                $errors[] = get_string('variablerange', 'qtype_sandbox', $a);
                continue;
            }
            if (count($definitions) >= self::MAX_VARIABLES) {
                $errors[] = get_string('variabletoomany', 'qtype_sandbox', self::MAX_VARIABLES);
                break;
            }
            $definitions[$match[1]] = $definition;
        }
        return [$definitions, $errors];
    }

    /**
     * Parse the values of one variable.
     *
     * @param string $text
     * @return array|null Null when a range is empty or too large.
     */
    private static function parse_values(string $text): ?array {
        if (!preg_match('/^(' . self::NUMBER . ')\s*\.\.\s*(' . self::NUMBER . ')$/', $text, $match)) {
            $choices = array_values(array_unique(array_map('trim', explode('|', $text))));
            return ['count' => count($choices), 'choices' => $choices];
        }
        $places = fn(string $value): int => strlen(explode('.', $value)[1] ?? '');
        $decimals = max($places($match[1]), $places($match[2]));
        $min = (int)round((float)$match[1] * 10 ** $decimals);
        $count = (int)round((float)$match[2] * 10 ** $decimals) - $min + 1;
        if ($count < 1 || $count > self::MAX_VALUES) {
            return null;
        }
        return ['count' => $count, 'min' => $min, 'decimals' => $decimals];
    }

    /**
     * Number of variants of a question.
     *
     * @param array $definitions
     * @return int
     */
    public static function count_variants(array $definitions): int {
        $count = 1;
        foreach ($definitions as $definition) {
            $count *= $definition['count'];
            if ($count >= self::MAX_VARIANTS) {
                return self::MAX_VARIANTS;
            }
        }
        return $count;
    }

    /**
     * Values of a variant.
     *
     * With few combinations every variant is a different one. Otherwise the values are spread over all combinations.
     *
     * @param array $definitions
     * @param int $variant Number of the variant, starting at 1.
     * @return array<string, string>
     */
    public static function choose(array $definitions, int $variant): array {
        $values = [];
        $exhaustive = self::count_variants($definitions) < self::MAX_VARIANTS;
        $index = max(0, $variant - 1);
        foreach ($definitions as $name => $definition) {
            if ($exhaustive) {
                $choice = $index % $definition['count'];
                $index = intdiv($index, $definition['count']);
            } else {
                $choice = hexdec(substr(sha1($variant . '|' . $name), 0, 12)) % $definition['count'];
            }
            $values[$name] = isset($definition['choices']) ? $definition['choices'][$choice]
                : number_format(($definition['min'] + $choice) / 10 ** $definition['decimals'], $definition['decimals'], '.', '');
        }
        return $values;
    }

    /**
     * Replace placeholders. Unknown names stay as they are, because shell and template code may contain double braces.
     *
     * @param string $text
     * @param string[] $values Values by name.
     * @param callable|null $escape Applied to each value, for text inside HTML, JSON or a regular expression.
     * @return string
     */
    public static function substitute(string $text, array $values, ?callable $escape = null): string {
        if (!$values || !str_contains($text, '{{')) {
            return $text;
        }
        return preg_replace_callback(
            '/\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}/',
            function (array $match) use ($values, $escape): string {
                if (!isset($values[$match[1]])) {
                    return $match[0];
                }
                return $escape ? $escape($values[$match[1]]) : $values[$match[1]];
            },
            $text
        );
    }

    /**
     * Escape a value for use inside a JSON string.
     *
     * @param string $value
     * @return string
     */
    public static function escape_json(string $value): string {
        return substr(json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
    }
}
