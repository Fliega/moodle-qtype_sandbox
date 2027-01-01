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
 * Parses and formats the state assertions teachers write for a dataset.
 *
 * SQL modes: verification queries, each ending with a semicolon, optionally labelled by a "-- label" comment line.
 * Shell modes: one check per line, for example "mode /etc/app.conf 0640" or "contains /srv/app/.env DEBUG=false".
 * The parsed form is stored as JSON in qtype_sandbox_datasets.assertionsjson.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class assertions {
    /** @var array<string, int> Filesystem checks and the number of arguments after the path (-1 means rest of line). */
    public const CLI_CHECKS = [
        'exists' => 0,
        'missing' => 0,
        'file' => 0,
        'dir' => 0,
        'content' => 0,
        'mode' => 1,
        'owner' => 1,
        'equals' => -1,
        'contains' => -1,
        'matches' => -1,
    ];

    /**
     * Parse assertion text for a mode.
     *
     * @param string $mode Sandbox mode.
     * @param string $text Text as typed in the form.
     * @return array [list of assertion arrays, list of error strings with line numbers]
     */
    public static function parse(string $mode, string $text): array {
        if (trim($text) === '') {
            return [[], []];
        }
        return config::is_sql($mode) ? self::parse_sql($text) : self::parse_cli($text);
    }

    /**
     * Parse verification queries.
     *
     * @param string $text
     * @return array [assertions, errors]
     */
    private static function parse_sql(string $text): array {
        $items = [];
        $current = '';
        $label = '';
        $quote = '';
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($quote !== '') {
                $current .= $c;
                if ($c === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                $current .= $c;
                continue;
            }
            if ($c === '-' && ($text[$i + 1] ?? '') === '-') {
                $end = strpos($text, "\n", $i);
                $end = $end === false ? $len : $end;
                $comment = trim(substr($text, $i + 2, $end - $i - 2));
                if (trim($current) === '' && $comment !== '') {
                    $label = $comment;
                }
                // The line break still separates the words around the comment.
                $i = $end - 1;
                continue;
            }
            if ($c === ';') {
                if (trim($current) !== '') {
                    $items[] = ['type' => 'query', 'label' => $label, 'sql' => trim($current)];
                }
                $current = '';
                $label = '';
                continue;
            }
            $current .= $c;
        }
        $errors = [];
        if ($quote !== '') {
            $errors[] = get_string('assertionunclosedquote', 'qtype_sandbox');
        }
        if (trim($current) !== '') {
            $items[] = ['type' => 'query', 'label' => $label, 'sql' => trim($current)];
        }
        foreach ($items as $index => $item) {
            if (
                !preg_match(
                    '/^\s*(select|with|pragma\s+table_info|pragma\s+index_list|pragma\s+foreign_key_list)\b/i',
                    $item['sql']
                )
            ) {
                $errors[] = get_string('assertionnotselect', 'qtype_sandbox', $index + 1);
            }
        }
        return [$items, $errors];
    }

    /**
     * Parse filesystem checks.
     *
     * @param string $text
     * @return array [assertions, errors]
     */
    private static function parse_cli(string $text): array {
        $items = [];
        $errors = [];
        foreach (preg_split('/\R/', $text) as $number => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $a = (object)['line' => $number + 1, 'text' => $line];
            [$check, $rest] = array_pad(preg_split('/\s+/', $line, 2), 2, '');
            $check = strtolower($check);
            if (!array_key_exists($check, self::CLI_CHECKS)) {
                $errors[] = get_string('assertionunknowncheck', 'qtype_sandbox', $a);
                continue;
            }
            [$path, $rest] = self::take_path($rest);
            if ($path === '' || $path[0] !== '/') {
                $errors[] = get_string('assertionabsolutepath', 'qtype_sandbox', $a);
                continue;
            }
            $item = ['type' => $check, 'path' => $path];
            $args = self::CLI_CHECKS[$check];
            if ($args === 1) {
                $value = trim($rest);
                if ($check === 'mode' && !preg_match('/^[0-7]{3,4}$/', $value)) {
                    $errors[] = get_string('assertionbadmode', 'qtype_sandbox', $a);
                    continue;
                }
                if ($check === 'owner' && !preg_match('/^[a-z_][a-z0-9_.-]*(:[a-z_][a-z0-9_.-]*)?$/i', $value)) {
                    $errors[] = get_string('assertionbadowner', 'qtype_sandbox', $a);
                    continue;
                }
                $item['value'] = $check === 'mode' ? str_pad($value, 4, '0', STR_PAD_LEFT) : $value;
            } else if ($args === -1) {
                $value = ltrim($rest);
                if ($value === '') {
                    $errors[] = get_string('assertionmissingvalue', 'qtype_sandbox', $a);
                    continue;
                }
                if ($check === 'matches' && !pattern::is_valid($value)) {
                    $errors[] = get_string('assertionbadregex', 'qtype_sandbox', $a);
                    continue;
                }
                $item['value'] = $value;
            } else if (trim($rest) !== '') {
                $errors[] = get_string('assertionextratext', 'qtype_sandbox', $a);
                continue;
            }
            $items[] = $item;
        }
        return [$items, $errors];
    }

    /**
     * Split a possibly double-quoted path from the rest of a line.
     *
     * @param string $text
     * @return array [path, rest]
     */
    private static function take_path(string $text): array {
        $text = ltrim($text);
        if ($text !== '' && $text[0] === '"') {
            $end = strpos($text, '"', 1);
            if ($end !== false) {
                return [substr($text, 1, $end - 1), substr($text, $end + 1)];
            }
        }
        $parts = preg_split('/\s+/', $text, 2);
        return [$parts[0] ?? '', $parts[1] ?? ''];
    }

    /**
     * Format stored assertions back into the text the form shows.
     *
     * @param string|null $json
     * @return string
     */
    public static function format(?string $json): string {
        $items = self::decode($json);
        $lines = [];
        foreach ($items as $item) {
            if (($item['type'] ?? '') === 'query') {
                $lines[] = (($item['label'] ?? '') !== '' ? '-- ' . $item['label'] . "\n" : '') . $item['sql'] . ';';
                continue;
            }
            $path = str_contains($item['path'], ' ') ? '"' . $item['path'] . '"' : $item['path'];
            $lines[] = trim($item['type'] . ' ' . $path . (isset($item['value']) ? ' ' . $item['value'] : ''));
        }
        return implode("\n", $lines);
    }

    /**
     * Decode stored assertions.
     *
     * @param string|null $json
     * @return array
     */
    public static function decode(?string $json): array {
        if ($json === null || $json === '') {
            return [];
        }
        $items = json_decode($json, true);
        if (!is_array($items)) {
            return [];
        }
        // An edited import file can hold anything here.
        return array_values(array_filter($items, fn($item): bool => is_array($item) && isset($item['type'])
            && ($item['type'] === 'query' ? isset($item['sql']) : isset($item['path']))
            && array_filter($item, is_string(...)) === $item));
    }

    /**
     * Encode parsed assertions for storage (null when there are none).
     *
     * @param array $items
     * @return string|null
     */
    public static function encode(array $items): ?string {
        return $items ? json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
    }
}
