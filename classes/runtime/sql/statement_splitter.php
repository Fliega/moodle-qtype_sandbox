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

namespace qtype_sandbox\runtime\sql;

/**
 * Splits SQL scripts into statements and tokens the way SQLite reads them.
 *
 * Strings, quoted identifiers and comments may contain semicolons, and the body of a trigger contains whole statements.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class statement_splitter {
    /** @var int Number of leading words kept for each statement. */
    private const LEADING_WORDS = 8;

    /** @var string One token at the current offset; the group names are the token types. */
    private const TOKEN = '~\G(?:
        (?<skip>\s++|--[^\n]*+|/\*(?:[^*]++|\*(?!/))*+(?:\*/|\z))
        |(?<word>[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*+)
        |(?<string>\'(?:[^\']++|\'\')*+(?:\'|\z))
        |(?<quoted>"(?:[^"]++|"")*+(?:"|\z)|\x60(?:[^\x60]++|\x60\x60)*+(?:\x60|\z)|\[[^\]]*+(?:\]|\z))
        |(?<number>0[xX][0-9A-Fa-f]++|(?:\d++(?:\.\d*+)?|\.\d++)(?:[eE][+-]?\d++)?)
        |(?<operator><>|<=|>=|!=|==|\|\||->>|->|<<|>>|.)
        )~sx';

    /**
     * Split a script into statements.
     *
     * Statements that consist only of white space and comments are left out.
     *
     * @param string $sql
     * @return \Generator Yields ['sql' => statement without its semicolon, 'words' => leading words in upper case].
     */
    public static function split(string $sql): \Generator {
        $start = 0;
        $words = [];
        $leading = true;
        $recent = '';
        foreach (self::scan($sql) as [$type, $text, $offset]) {
            if ($text === ';' && self::ends_statement($words, $recent)) {
                if ($recent !== '') {
                    yield ['sql' => trim(substr($sql, $start, $offset - $start)), 'words' => $words];
                }
                $start = $offset + 1;
                $words = [];
                $leading = true;
                $recent = '';
                continue;
            }
            $leading = $leading && $type === 'word' && count($words) < self::LEADING_WORDS;
            if ($leading) {
                $words[] = strtoupper($text);
            }
            $recent = ($recent === ';' ? ';' : '') . strtoupper($text);
        }
        if ($recent !== '') {
            yield ['sql' => trim(substr($sql, $start)), 'words' => $words];
        }
    }

    /**
     * All tokens of a statement or script, without white space and comments.
     *
     * @param string $sql
     * @return array List of [type, text], type is word, string, quoted, number or operator.
     */
    public static function tokens(string $sql): array {
        $tokens = [];
        foreach (self::scan($sql) as [$type, $text]) {
            $tokens[] = [$type, $text];
        }
        return $tokens;
    }

    /**
     * A statement or script with a space in place of each comment.
     *
     * @param string $sql
     * @return string
     */
    public static function without_comments(string $sql): string {
        $text = '';
        $end = 0;
        foreach (self::scan($sql) as [, $token, $offset]) {
            $gap = substr($sql, $end, $offset - $end);
            $text .= (trim($gap) === '' ? $gap : ' ') . $token;
            $end = $offset + strlen($token);
        }
        return $text;
    }

    /**
     * The words of a statement after an EXPLAIN or EXPLAIN QUERY PLAN prefix.
     *
     * @param string[] $words Leading words in upper case.
     * @return string[]
     */
    public static function without_explain(array $words): array {
        if (($words[0] ?? '') !== 'EXPLAIN') {
            return $words;
        }
        return array_slice($words, array_slice($words, 1, 2) === ['QUERY', 'PLAN'] ? 3 : 1);
    }

    /**
     * Whether a semicolon ends the statement. Inside a trigger only the one after "; END" does.
     *
     * @param string[] $words Leading words of the statement.
     * @param string $recent The previous token, prefixed by a semicolon if one came before it.
     * @return bool
     */
    private static function ends_statement(array $words, string $recent): bool {
        $words = self::without_explain($words);
        if (($words[0] ?? '') !== 'CREATE') {
            return true;
        }
        $kind = in_array($words[1] ?? '', ['TEMP', 'TEMPORARY'], true) ? ($words[2] ?? '') : ($words[1] ?? '');
        return $kind !== 'TRIGGER' || $recent === ';END';
    }

    /**
     * Read the tokens of a script one after the other.
     *
     * @param string $sql
     * @return \Generator Yields [type, text, offset].
     * @throws sql_error When the script cannot be read to its end.
     */
    private static function scan(string $sql): \Generator {
        $offset = 0;
        $length = strlen($sql);
        while ($offset < $length) {
            if (!preg_match(self::TOKEN, $sql, $match, PREG_UNMATCHED_AS_NULL, $offset)) {
                throw new sql_error(sqlite_runner::STATUS_LIMIT, 'toolarge');
            }
            $text = $match[0];
            if ($match['skip'] === null) {
                foreach (['word', 'string', 'quoted', 'number', 'operator'] as $type) {
                    if (($match[$type] ?? null) !== null) {
                        yield [$type, $text, $offset];
                        break;
                    }
                }
            }
            $offset += strlen($text);
        }
    }
}
