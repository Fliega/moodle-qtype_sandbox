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

/**
 * Site settings of the SQL and terminal sandbox question type.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use qtype_sandbox\local\config;
use qtype_sandbox\local\environment;

if ($ADMIN->fulltree) {
    // Readiness strip: what works on this server and what to do next.
    $items = '';
    $badges = [
        environment::OK => 'text-bg-success',
        environment::WARNING => 'text-bg-warning',
        environment::ERROR => 'text-bg-danger',
    ];
    foreach (environment::checks() as $check) {
        $badge = html_writer::span(
            get_string('status' . $check['status'], 'qtype_sandbox'),
            'badge rounded-pill ' . $badges[$check['status']] . ' me-2'
        );
        $items .= html_writer::tag('li', $badge . html_writer::tag('strong', s($check['label'])) . ' '
            . html_writer::span(s($check['detail']), 'text-body-secondary'), ['class' => 'mb-1']);
    }
    $settings->add(new admin_setting_heading(
        'qtype_sandbox/readiness',
        get_string('readiness', 'qtype_sandbox'),
        html_writer::tag('ul', $items, ['class' => 'qsb-readiness list-unstyled mb-0'])
    ));

    // Defaults for new questions.
    $settings->add(new admin_setting_heading(
        'qtype_sandbox/defaultsheading',
        get_string('defaultsheading', 'qtype_sandbox'),
        get_string('defaultsheading_desc', 'qtype_sandbox')
    ));
    $modes = [];
    foreach (config::MODES as $mode) {
        $modes[$mode] = get_string('mode_' . $mode, 'qtype_sandbox');
    }
    $settings->add(new admin_setting_configselect(
        'qtype_sandbox/defaultmode',
        get_string('defaultmode', 'qtype_sandbox'),
        get_string('defaultmode_desc', 'qtype_sandbox'),
        config::MODE_SQL_QUERY,
        $modes
    ));
    $methods = [];
    foreach (config::GRADING_METHODS as $method) {
        $methods[$method] = get_string('grading_' . $method, 'qtype_sandbox');
    }
    $settings->add(new admin_setting_configselect(
        'qtype_sandbox/defaultgradingmethod',
        get_string('defaultgradingmethod', 'qtype_sandbox'),
        get_string('defaultgradingmethod_desc', 'qtype_sandbox'),
        config::GRADING_WEIGHTED,
        $methods
    ));

    // Server-side grading limits.
    $settings->add(new admin_setting_heading(
        'qtype_sandbox/limitsheading',
        get_string('limitsheading', 'qtype_sandbox'),
        get_string('limitsheading_desc', 'qtype_sandbox')
    ));
    $settings->add(new admin_setting_configselect(
        'qtype_sandbox/isolation',
        get_string('isolation', 'qtype_sandbox'),
        get_string('isolation_desc', 'qtype_sandbox'),
        'auto',
        [
            'auto' => get_string('isolation_auto', 'qtype_sandbox'),
            'process' => get_string('isolation_process', 'qtype_sandbox'),
            'inprocess' => get_string('isolation_inprocess', 'qtype_sandbox'),
        ]
    ));
    $setting = new admin_setting_configduration(
        'qtype_sandbox/timelimit',
        get_string('timelimit', 'qtype_sandbox'),
        get_string('timelimit_desc', 'qtype_sandbox'),
        5,
        1
    );
    $setting->set_min_duration(1);
    $setting->set_max_duration(60);
    $settings->add($setting);
    $settings->add(new admin_setting_configtext(
        'qtype_sandbox/maxanswerbytes',
        get_string('maxanswerbytes', 'qtype_sandbox'),
        get_string('maxanswerbytes_desc', 'qtype_sandbox'),
        65536,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'qtype_sandbox/maxseedbytes',
        get_string('maxseedbytes', 'qtype_sandbox'),
        get_string('maxseedbytes_desc', 'qtype_sandbox'),
        2097152,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'qtype_sandbox/maxresultrows',
        get_string('maxresultrows', 'qtype_sandbox'),
        get_string('maxresultrows_desc', 'qtype_sandbox'),
        5000,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'qtype_sandbox/maxpreviewrows',
        get_string('maxpreviewrows', 'qtype_sandbox'),
        get_string('maxpreviewrows_desc', 'qtype_sandbox'),
        500,
        PARAM_INT
    ));
}
