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
 * A terminal on top of a shell session: prompt, history, Tab completion, Ctrl+C and Ctrl+L.
 *
 * @module     qtype_sandbox/terminal
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const MAX_LINES = 2000;
const MAX_HISTORY = 200;

const element = (tag, className, text = '') => {
    const node = document.createElement(tag);
    node.className = className;
    node.textContent = text;
    return node;
};

/**
 * Terminal widget.
 */
export default class Terminal {
    /**
     * Create a terminal.
     *
     * @param {HTMLElement} container
     * @param {object} session A ShellSession.
     * @param {object} strings Labels: input.
     * @param {Function} onRun Called with the command and its result after every command.
     */
    constructor(container, session, strings, onRun) {
        this.session = session;
        this.onRun = onRun;
        this.history = [];
        this.position = 0;
        this.draft = '';
        this.root = element('div', 'qsb-terminal');
        this.output = element('div', 'qsb-terminal-output');
        this.output.setAttribute('role', 'log');
        this.output.setAttribute('aria-live', 'polite');
        const line = element('div', 'qsb-terminal-line');
        this.prompt = element('span', 'qsb-terminal-prompt', session.prompt());
        this.input = element('input', 'qsb-terminal-input');
        this.input.type = 'text';
        this.input.spellcheck = false;
        this.input.autocomplete = 'off';
        this.input.setAttribute('autocapitalize', 'off');
        this.input.setAttribute('aria-label', strings.input);
        line.append(this.prompt, this.input);
        this.root.append(this.output, line);
        container.append(this.root);
        this.root.addEventListener('click', () => {
            if (!window.getSelection().toString()) {
                this.input.focus();
            }
        });
        this.input.addEventListener('keydown', (event) => this.key(event));
    }

    key(event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            this.submit(this.input.value);
        } else if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
            event.preventDefault();
            this.browse(event.key === 'ArrowUp' ? -1 : 1);
        } else if (event.key === 'Tab' && !event.shiftKey && this.input.value.trim() !== '') {
            event.preventDefault();
            this.complete();
        } else if (event.ctrlKey && event.key === 'c') {
            if (!this.input.selectionStart || this.input.selectionStart === this.input.selectionEnd) {
                event.preventDefault();
                this.print(this.session.prompt() + this.input.value + '^C\n', 'qsb-terminal-echo');
                this.input.value = '';
                this.position = this.history.length;
            }
        } else if (event.ctrlKey && event.key === 'l') {
            event.preventDefault();
            this.clear();
        }
    }

    browse(step) {
        if (this.position === this.history.length) {
            this.draft = this.input.value;
        }
        this.position = Math.max(0, Math.min(this.history.length, this.position + step));
        this.input.value = this.position === this.history.length ? this.draft : this.history[this.position];
        const end = this.input.value.length;
        this.input.setSelectionRange(end, end);
    }

    complete() {
        const value = this.input.value.slice(0, this.input.selectionStart);
        const rest = this.input.value.slice(this.input.selectionStart);
        const options = this.session.complete(value);
        const word = value.split(/\s+/).pop();
        if (!options.length) {
            return;
        }
        let common = options[0];
        for (const option of options) {
            while (!option.startsWith(common)) {
                common = common.slice(0, -1);
            }
        }
        if (options.length > 1 && common === word) {
            this.print(this.session.prompt() + this.input.value + '\n', 'qsb-terminal-echo');
            this.print(options.join('  ') + '\n');
            return;
        }
        const suffix = options.length === 1 && !common.endsWith('/') ? ' ' : '';
        const head = value.slice(0, value.length - word.length) + common + suffix;
        this.input.value = head + rest;
        this.input.setSelectionRange(head.length, head.length);
    }

    /**
     * Run a command as if it was typed.
     *
     * @param {string} command
     */
    submit(command) {
        this.print(this.session.prompt() + command + '\n', 'qsb-terminal-echo');
        this.input.value = '';
        if (command.trim() !== '') {
            if (this.history[this.history.length - 1] !== command) {
                this.history.push(command);
                this.history.splice(0, this.history.length - MAX_HISTORY);
            }
        }
        this.position = this.history.length;
        this.draft = '';
        if (command.trim() === 'history') {
            this.print(this.history.map((item, i) => String(i + 1).padStart(5) + '  ' + item).join('\n') + '\n');
            return;
        }
        if (command.trim() === '') {
            return;
        }
        const result = this.session.run(command);
        if (result.clear) {
            this.clear();
        }
        this.print(result.output);
        this.prompt.textContent = this.session.prompt();
        this.onRun(command, result);
    }

    print(text, className = '') {
        if (text === '') {
            return;
        }
        this.output.append(element('span', 'qsb-terminal-text ' + className, text));
        while (this.output.childNodes.length > MAX_LINES) {
            this.output.firstChild.remove();
        }
        this.output.scrollTop = this.output.scrollHeight;
    }

    clear() {
        this.output.replaceChildren();
    }

    /**
     * Start again from the seed.
     */
    reset() {
        this.session.reset();
        this.clear();
        this.prompt.textContent = this.session.prompt();
    }
}
