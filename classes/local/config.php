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
 * Modes, grading strategies and the JSON option blocks stored with each question.
 *
 * Every read of comparisonconfig and uiconfig goes through this class, so missing keys always get a default and
 * unknown keys or out-of-range values never reach the grader or the browser.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class config {
    /** @var string SQL query graded on its result table. */
    public const MODE_SQL_QUERY = 'sql_query';

    /** @var string SQL statements graded on the final database state. */
    public const MODE_SQL_DML = 'sql_dml';

    /** @var string Shell investigation graded on standard output. */
    public const MODE_CLI_READ = 'cli_read';

    /** @var string Shell remediation graded on the final filesystem state. */
    public const MODE_CLI_MUTATE = 'cli_mutate';

    /** @var string[] All sandbox modes. */
    public const MODES = [self::MODE_SQL_QUERY, self::MODE_SQL_DML, self::MODE_CLI_READ, self::MODE_CLI_MUTATE];

    /** @var string Proportional credit across datasets and partial row and column overlap. */
    public const GRADING_WEIGHTED = 'weighted_partial';

    /** @var string Full marks only when every dataset passes and no rule is violated. */
    public const GRADING_ALL_OR_NOTHING = 'all_or_nothing';

    /** @var string Automatic suggestion, final mark given by the teacher. */
    public const GRADING_RUBRIC_HYBRID = 'rubric_hybrid';

    /** @var string[] All grading strategies. */
    public const GRADING_METHODS = [self::GRADING_WEIGHTED, self::GRADING_ALL_OR_NOTHING, self::GRADING_RUBRIC_HYBRID];

    /** @var string[] Rule types. */
    public const RULE_TYPES = ['require', 'forbid', 'planrequire', 'planforbid'];

    /** @var string[] How standard output is compared in cli_read mode. */
    public const STDOUT_MODES = ['exact', 'trim', 'ignorecase', 'set', 'regex'];

    /** @var string[] What the student submits in cli_read mode. */
    public const CLI_RESPONSES = ['command', 'value'];

    /** @var string[] Workbench colour themes. */
    public const THEMES = ['auto', 'light', 'dark'];

    /** @var int Maximum number of hidden datasets. */
    public const MAX_HIDDEN_DATASETS = 5;

    /** @var int Maximum number of structural rules. */
    public const MAX_RULES = 20;

    /**
     * Default comparison settings.
     *
     * @return array
     */
    public static function comparison_defaults(): array {
        return [
            'strictcolumnnames' => false,
            'strictroworder' => false,
            'ignoreextracolumns' => false,
            'floattolerance' => 0.0001,
            'partialcredit' => true,
            'stdoutmode' => 'trim',
            'cliresponse' => 'command',
            'allowrecursive' => false,
            'allowsudo' => false,
            'planprobe' => '',
        ];
    }

    /**
     * Default workbench settings.
     *
     * @return array
     */
    public static function ui_defaults(): array {
        return [
            'showschema' => true,
            'showfiletree' => true,
            'allowqueryplan' => true,
            'revealhidden' => false,
            'editortheme' => 'auto',
            'editorlines' => 12,
        ];
    }

    /**
     * Whether a mode works with SQLite.
     *
     * @param string $mode
     * @return bool
     */
    public static function is_sql(string $mode): bool {
        return $mode === self::MODE_SQL_QUERY || $mode === self::MODE_SQL_DML;
    }

    /**
     * Whether a mode is graded on a final state rather than on output.
     *
     * @param string $mode
     * @return bool
     */
    public static function is_state_mode(string $mode): bool {
        return $mode === self::MODE_SQL_DML || $mode === self::MODE_CLI_MUTATE;
    }

    /**
     * Decode and normalise stored comparison settings.
     *
     * @param string|null $json
     * @return array
     */
    public static function comparison(?string $json): array {
        return self::normalise_comparison(self::decode($json));
    }

    /**
     * Decode and normalise stored workbench settings.
     *
     * @param string|null $json
     * @return array
     */
    public static function ui(?string $json): array {
        return self::normalise_ui(self::decode($json));
    }

    /**
     * Normalise comparison settings from any source (form, import, storage).
     *
     * @param array $values
     * @return array
     */
    public static function normalise_comparison(array $values): array {
        $out = self::comparison_defaults();
        foreach (
            ['strictcolumnnames', 'strictroworder', 'ignoreextracolumns', 'partialcredit', 'allowrecursive',
                'allowsudo'] as $key
        ) {
            if (array_key_exists($key, $values)) {
                $out[$key] = !empty($values[$key]);
            }
        }
        if (isset($values['floattolerance']) && is_numeric($values['floattolerance'])) {
            $out['floattolerance'] = max(0.0, min(1000000.0, (float)$values['floattolerance']));
        }
        if (isset($values['stdoutmode']) && in_array($values['stdoutmode'], self::STDOUT_MODES, true)) {
            $out['stdoutmode'] = $values['stdoutmode'];
        }
        if (isset($values['cliresponse']) && in_array($values['cliresponse'], self::CLI_RESPONSES, true)) {
            $out['cliresponse'] = $values['cliresponse'];
        }
        if (isset($values['planprobe']) && is_string($values['planprobe'])) {
            $out['planprobe'] = trim($values['planprobe']);
        }
        return $out;
    }

    /**
     * Normalise workbench settings from any source.
     *
     * @param array $values
     * @return array
     */
    public static function normalise_ui(array $values): array {
        $out = self::ui_defaults();
        foreach (['showschema', 'showfiletree', 'allowqueryplan', 'revealhidden'] as $key) {
            if (array_key_exists($key, $values)) {
                $out[$key] = !empty($values[$key]);
            }
        }
        if (isset($values['editortheme']) && in_array($values['editortheme'], self::THEMES, true)) {
            $out['editortheme'] = $values['editortheme'];
        }
        if (isset($values['editorlines']) && is_numeric($values['editorlines'])) {
            $out['editorlines'] = max(4, min(40, (int)$values['editorlines']));
        }
        return $out;
    }

    /**
     * Collect comparison settings from flat form or import data.
     *
     * @param object $data Object with comparison keys as properties.
     * @return array
     */
    public static function comparison_from_object(object $data): array {
        $values = [];
        foreach (array_keys(self::comparison_defaults()) as $key) {
            if (property_exists($data, $key)) {
                $values[$key] = $data->$key;
            }
        }
        return self::normalise_comparison($values);
    }

    /**
     * Collect workbench settings from flat form or import data.
     *
     * @param object $data Object with workbench keys as properties.
     * @return array
     */
    public static function ui_from_object(object $data): array {
        $values = [];
        foreach (array_keys(self::ui_defaults()) as $key) {
            if (property_exists($data, $key)) {
                $values[$key] = $data->$key;
            }
        }
        return self::normalise_ui($values);
    }

    /**
     * Encode settings for storage with a stable key order.
     *
     * @param array $values
     * @return string
     */
    public static function encode(array $values): string {
        return json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Decode a JSON object, returning an empty array for anything else.
     *
     * @param string|null $json
     * @return array
     */
    private static function decode(?string $json): array {
        if ($json === null || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * A site-level plugin setting as an integer within bounds.
     *
     * @param string $name
     * @param int $default
     * @param int $min
     * @param int $max
     * @return int
     */
    public static function site_int(string $name, int $default, int $min, int $max): int {
        $value = get_config('qtype_sandbox', $name);
        if ($value === false || !is_numeric($value)) {
            return $default;
        }
        return max($min, min($max, (int)$value));
    }
}
