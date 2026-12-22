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
 * Registry of the emulated utilities and the modules that implement them.
 *
 * @module     qtype_sandbox/shell/utilities
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import * as awk from 'qtype_sandbox/shell/awk';
import * as diff from 'qtype_sandbox/shell/diff';
import * as file from 'qtype_sandbox/shell/file_utilities';
import * as find from 'qtype_sandbox/shell/find';
import * as grep from 'qtype_sandbox/shell/grep';
import * as jq from 'qtype_sandbox/shell/jq';
import * as sed from 'qtype_sandbox/shell/sed';
import * as sort from 'qtype_sandbox/shell/sort';
import * as text from 'qtype_sandbox/shell/text_utilities';

const COMMANDS = {
    awk: awk.run,
    basename: file.basename,
    cat: text.cat,
    chgrp: file.chgrp,
    chmod: file.chmod,
    chown: file.chown,
    cp: file.cp,
    cut: text.cut,
    diff: diff.run,
    dirname: file.dirname,
    egrep: grep.run,
    fgrep: grep.run,
    find: find.run,
    grep: grep.run,
    head: text.head,
    jq: jq.run,
    ls: file.ls,
    mkdir: file.mkdir,
    mv: file.mv,
    nl: text.nl,
    paste: text.paste,
    rev: text.rev,
    rm: file.rm,
    rmdir: file.rmdir,
    sed: sed.run,
    seq: text.seq,
    sort: sort.run,
    stat: file.stat,
    tac: text.tac,
    tail: text.tail,
    tee: file.tee,
    touch: file.touch,
    tr: text.tr,
    uniq: text.uniq,
    wc: text.wc,
    xargs: text.xargs,
};

/**
 * Whether a utility exists.
 *
 * @param {string} name
 * @returns {boolean}
 */
export const has = (name) => Object.prototype.hasOwnProperty.call(COMMANDS, name);

/**
 * Names of all utilities.
 *
 * @returns {string[]}
 */
export const names = () => Object.keys(COMMANDS);

/**
 * Run a utility; output and exit status are left in the command.
 *
 * @param {object} command
 */
export const run = (command) => COMMANDS[command.name](command);
