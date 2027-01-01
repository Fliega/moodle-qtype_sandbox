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
 * Loads the modules of amd/src for the JavaScript tests, with stand-ins for the modules of Moodle.
 *
 * - The texts come from the language file of the plugin. A text that does not exist there fails the test.
 * - Templates of the plugin are really rendered.
 * - "server" answers web services and other requests, or refuses, hangs, sends 503, or asks to log in again.
 * - A module of Moodle without a stand-in has to be named with stub(), so that nothing is left out in silence.
 *
 * @module     qtype_sandbox/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {existsSync, readdirSync, readFileSync} from 'node:fs';
import {registerHooks} from 'node:module';
import {dirname, join} from 'node:path';
import {fileURLToPath, pathToFileURL} from 'node:url';
import * as dom from './dom.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '../../..');
export const COMPONENT = /component\s*=\s*'(\w+)'/.exec(readFileSync(join(ROOT, 'version.php'), 'utf8'))[1];

/** Texts of the plugin, read from its language file. */
export const texts = {};
{
    const file = join(ROOT, 'lang/en', [`${COMPONENT}.php`, `${COMPONENT.replace(/^mod_/, '')}.php`].find((name) => existsSync(join(ROOT, 'lang/en', name))));
    for (const [, key, single, double] of readFileSync(file, 'utf8').matchAll(/^\$string\['([^']+)'\]\s*=\s*(?:'((?:[^'\\]|\\.)*)'|"((?:[^"\\]|\\.)*)")\s*;/gms)) {
        texts[key] = single !== undefined ? single.replace(/\\(['\\])/g, '$1') : double.replace(/\\n/g, '\n').replace(/\\(["\\$])/g, '$1');
    }
}

/** A text as Moodle returns it. Texts of other components look like [key, component]. */
export const text = (key, component = COMPONENT, a = undefined) => {
    if (component !== COMPONENT && component !== COMPONENT.replace(/^mod_/, '')) {
        return `[${key}, ${component || 'core'}]`;
    }
    if (!(key in texts)) {
        throw new Error(`The language file has no text "${key}"`);
    }
    return texts[key].replace(/\{\$a(?:->(\w+))?\}/g, (all, field) => {
        const value = field ? a?.[field] : a;
        if (value === undefined || value === null) {
            throw new Error(`The text "${key}" needs ${all}`);
        }
        return String(value);
    });
};

/** What a test can look at afterwards. */
export const seen = {};

/** The server. */
export const server = {
    /** Sets the answers: name of a web service or part of an address, and a value, an error or a function of the arguments. */
    answers(list) {
        Object.assign(this.list, list);
    },
    /** How the server behaves: "ok", "refused", "hanging", "down" (503), "loggedout" or "garbage" (status 200 with an error page). */
    state: 'ok',
    list: {},
    /** Requests so far, each with name and args. */
    requests: [],
    named(name) {
        return this.requests.filter((one) => one.name.includes(name));
    },
};

const fault = (code, message, more = {}) => Object.assign(new Error(message), {errorcode: code, ...more});

/** Answer of the server to one request. */
const reply = async(name, args, signal) => {
    server.requests.push({name, args});
    const abort = () => Object.assign(new Error('This operation was aborted'), {name: signal?.reason?.name ?? 'AbortError'});
    if (signal?.aborted) {
        throw abort();
    }
    if (server.state === 'hanging') {
        return new Promise((resolve, reject) => signal?.addEventListener('abort', () => reject(abort())));
    }
    if (server.state === 'refused') {
        throw new TypeError('Failed to fetch');
    }
    const key = name in server.list ? name : Object.keys(server.list).find((one) => name.includes(one));
    if (key === undefined) {
        throw new Error(`The test has no answer for ${name}`);
    }
    const answer = typeof server.list[key] === 'function' ? await server.list[key](args) : await server.list[key];
    if (answer instanceof Error) {
        throw answer;
    }
    return structuredClone(answer);
};

/** Whether a web service of the plugin may be called without a login, as db/services.php says. */
const withoutlogin = (name) => {
    const file = join(ROOT, 'db/services.php');
    const [, rest] = existsSync(file) ? readFileSync(file, 'utf8').split(`'${name}'`) : [];
    return rest === undefined || /'loginrequired'\s*=>\s*false/.test(rest.split(/\n    \],?\n/)[0]);
};

/** core/ajax, with the sign-in page that Moodle opens when the login has ended. */
const ajax = (requests, async = true, loginrequired = true, nosessionupdate = false, timeout = 0) => requests.map(({methodname, args, done, fail}) => {
    const run = async() => {
        if (!loginrequired && !withoutlogin(methodname)) {
            // The address for calls without a login knows no session, so it always refuses such a service.
            server.requests.push({name: methodname, args});
            throw fault('servicerequireslogin', 'Web service is not available. (The session has been logged out or has expired.)');
        }
        if (server.state === 'loggedout') {
            server.requests.push({name: methodname, args});
            if (nosessionupdate) {
                // Moodle opens the sign-in page only for requests that keep the session alive.
                throw fault('servicerequireslogin', 'Web service is not available. (The session has been logged out or has expired.)');
            }
            seen.signin.push(methodname);
            return new Promise(() => undefined);
        }
        if (server.state === 'down' || server.state === 'garbage') {
            server.requests.push({name: methodname, args});
            throw fault('', server.state === 'down' ? 'Service Unavailable' : 'Unexpected token < in JSON');
        }
        if (server.state === 'hanging' && timeout) {
            server.requests.push({name: methodname, args});
            return new Promise((resolve, reject) => {
                setTimeout(() => reject(fault('', 'timeout')), timeout);
            });
        }
        return reply(methodname, args);
    };
    const promise = run();
    promise.then(done, fail ?? (() => undefined));
    // As in Moodle, this is a promise of jQuery with done(), fail() and always().
    promise.done = (listener) => {
        promise.then(listener, () => undefined);
        return promise;
    };
    promise.fail = (listener) => {
        promise.catch(listener);
        return promise;
    };
    promise.always = (listener) => {
        promise.then(listener, listener);
        return promise;
    };
    return promise;
});

/** fetch(), which also knows the address of the web services. */
const fetch = async(address, options = {}) => {
    const url = String(address);
    const calls = url.includes('/lib/ajax/service') ? JSON.parse(options.body) : null;
    const page = (body, status = 200, headers = {}) => ({
        ok: status >= 200 && status < 300, status, url, redirected: false, headers: new Headers(headers),
        text: async() => (typeof body === 'string' ? body : JSON.stringify(body)),
        json: async() => JSON.parse(typeof body === 'string' ? body : JSON.stringify(body)),
        blob: async() => new Blob([typeof body === 'string' ? body : JSON.stringify(body)]),
        arrayBuffer: async() => (body instanceof ArrayBuffer ? body : new TextEncoder().encode(typeof body === 'string' ? body : JSON.stringify(body)).buffer),
    });
    const name = calls ? calls.map((one) => one.methodname).join(',') : url;
    const args = calls ? calls[0].args : options.body ?? null;
    if (server.state === 'down' || server.state === 'garbage') {
        server.requests.push({name, args});
        return page('<!DOCTYPE html><title>Error</title>', server.state === 'down' ? 503 : 200, {'content-type': 'text/html'});
    }
    if (server.state === 'loggedout') {
        server.requests.push({name, args});
        return calls ? page([{error: true, exception: {errorcode: 'servicerequireslogin', message: 'Web service is not available (the session has been logged out)'}}])
            : page('<!DOCTYPE html><title>Log in</title>', 200, {'content-type': 'text/html'});
    }
    try {
        const answer = await reply(name, args, options.signal);
        return calls ? page([{error: false, data: answer}]) : answer?.ok === undefined ? page(answer) : {...page(answer.body ?? ''), ...answer};
    } catch (error) {
        if (calls && error.errorcode) {
            return page([{error: true, exception: {errorcode: error.errorcode, message: error.message}}]);
        }
        throw error;
    }
};
/** An error as a web service reports it. */
export const refusal = (errorcode, message = 'Refused') => fault(errorcode, message);

/** Mustache as Moodle uses it: sections, lists, partials and the helpers str, pix, js, uniqid, quote, cleanstr, userdate and shortentext. */
const render = (template, stack, scripts) => {
    const look = (name) => {
        if (name === '.') {
            return stack.at(-1);
        }
        const [first, ...rest] = name.split('.');
        const holder = [...stack].reverse().find((one) => one !== null && typeof one === 'object' && first in one);
        return rest.reduce((value, key) => value?.[key], holder?.[first]);
    };
    const html = (value) => String(value ?? '').replace(/[&<>"']/g, (sign) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[sign]));
    const helpers = {
        str: (inner) => {
            const [key, component, ...rest] = inner.split(',').map((one) => one.trim());
            let a = render(rest.join(','), stack, scripts).replace(/&quot;/g, '"');
            try {
                a = a.startsWith('{') ? JSON.parse(a) : a;
            } catch {
                throw new Error('Values of a text are not JSON: ' + a);
            }
            return text(render(key, stack, scripts), component === undefined ? 'core' : render(component, stack, scripts), a);
        },
        pix: (inner) => `<i class="icon" data-icon="${html(render(inner, stack, scripts).split(',')[0].trim())}"></i>`,
        js: (inner) => {
            scripts.push(render(inner, stack, scripts));
            return '';
        },
        quote: (inner) => JSON.stringify(render(inner, stack, scripts).trim()),
        userdate: (inner) => render(inner, stack, scripts).split(',')[0].trim(),
        shortentext: (inner) => render(inner, stack, scripts).split(',').slice(1).join(',').trim(),
    };
    helpers.cleanstr = (inner) => html(helpers.str(inner));
    let out = '';
    let rest = template;
    for (;;) {
        const tag = /\{\{\{\s*([^}]+?)\s*\}\}\}|\{\{\s*([#^/!>&$<]?)\s*([\s\S]*?)\s*\}\}/.exec(rest);
        if (!tag) {
            return out + rest;
        }
        out += rest.slice(0, tag.index);
        rest = rest.slice(tag.index + tag[0].length);
        const [, raw, kind, name] = tag;
        if (raw !== undefined || kind === '&') {
            out += String(look(raw ?? name) ?? '');
        } else if (kind === '') {
            out += name === 'uniqid' ? 'uniq1' : html(look(name));
        } else if (kind === '>') {
            out += render(source(render(name, stack, scripts)), stack, scripts);
        } else if ('#^$<'.includes(kind)) {
            let depth = 1;
            const inner = new RegExp(`\\{\\{\\s*([#^/$<])\\s*${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\s*\\}\\}`, 'g');
            let end = inner.exec(rest);
            for (; end; end = inner.exec(rest)) {
                depth += end[1] === '/' ? -1 : 1;
                if (!depth) {
                    break;
                }
            }
            if (!end) {
                throw new Error(`The section "${name}" has no end`);
            }
            const body = rest.slice(0, end.index);
            rest = rest.slice(end.index + end[0].length);
            const value = name in helpers ? null : look(name);
            const isempty = !value || (Array.isArray(value) && !value.length);
            if (kind === '$') {
                out += render(body, stack, scripts);
            } else if (name in helpers) {
                out += helpers[name](body);
            } else if (kind === '^') {
                out += isempty ? render(body, stack, scripts) : '';
            } else if (!isempty) {
                out += (Array.isArray(value) ? value : [value]).map((one) => render(body, [...stack, one], scripts)).join('');
            }
        }
    }
};
const source = (name) => {
    const [component, ...path] = name.split('/');
    const file = join(ROOT, 'templates', path.join('/') + '.mustache');
    if (component !== COMPONENT) {
        return `<div data-template="${name}"></div>`;
    }
    return readFileSync(file, 'utf8').replace(/\{\{![\s\S]*?\}\}/g, '');
};
/** HTML of a template of the plugin, for tests that need the page as the server prints it. */
export const template = (name, context = {}) => render(source(name.includes('/') ? name : `${COMPONENT}/${name}`), [{config: {wwwroot: 'https://moodle.test'}, ...context}], []);

const later = (value) => Promise.resolve(value);

/** A listener of jQuery for elements below another one: on('click', '[data-action]', ...). */
const delegated = (root, selector, listener) => (event) => {
    const found = event.target.closest?.(selector);
    if (found && root.contains(found)) {
        const own = event.currentTarget;
        event.currentTarget = found;
        listener(event);
        event.currentTarget = own;
    }
};

/** A dialogue of Moodle. Tests press its buttons with press('save'). */
class Modal {
    constructor(options = {}, type = 'modal') {
        this.type = type;
        this.options = options;
        this.root = document.createElement('div');
        this.root.className = 'modal';
        this.root.innerHTML = '<div class="modal-dialog"><div class="modal-content"><div class="modal-header"><h5 class="modal-title"></h5></div>'
            + '<div class="modal-body"></div><div class="modal-footer"></div></div></div>';
        this.isshown = false;
        seen.modals.push(this);
    }
    static async create(options = {}) {
        const modal = new this(options);
        const {title = options.templateContext?.title, body = '', footer = ''} = options;
        modal.setTitle(await title ?? '');
        modal.setBody(await body ?? '');
        modal.setFooter(await footer ?? '');
        if (options.buttons) {
            Object.entries(options.buttons).forEach(([name, label]) => modal.setButtonText(name, label));
        }
        if (options.show) {
            modal.show();
        }
        return modal;
    }
    async fill(place, value) {
        const html = await value;
        const node = this.root.querySelector(place);
        if (html instanceof dom.Node) {
            node.replaceChildren(html);
        } else {
            node.innerHTML = Array.isArray(html) ? html[0] : html?.html ?? html ?? '';
        }
    }
    setTitle(value) {
        return this.fill('.modal-title', value);
    }
    setBody(value) {
        return this.fill('.modal-body', value);
    }
    setFooter(value) {
        return this.fill('.modal-footer', value);
    }
    setBodyContent(value) {
        return this.setBody(value);
    }
    setSaveButtonText(label) {
        this.setButtonText('save', label);
    }
    setButtonText(name, label) {
        this.buttons = {...this.buttons, [name]: label};
    }
    setButtonDisabled(name, on) {
        this.disabled = {...this.disabled, [name]: on};
    }
    setLarge() {
        return undefined;
    }
    setRemoveOnClose() {
        return undefined;
    }
    setReturnElement(element) {
        this.back = element;
    }
    getRoot() {
        // Moodle returns a jQuery object here.
        const root = this.root;
        return {0: root, length: 1, get: () => root, find: (selector) => root.querySelectorAll(selector), addClass: (name) => root.classList.add(...name.split(' ')),
            on: (type, below, listener) => root.addEventListener(type, listener ? delegated(root, below, listener) : below), one: (type, listener) => root.addEventListener(type, listener, {once: true}),
            [Symbol.iterator]: () => [root][Symbol.iterator]()};
    }
    getModal() {
        return this.getRoot();
    }
    getBody() {
        const body = this.root.querySelector('.modal-body');
        return {0: body, length: 1, get: () => body, find: (selector) => body.querySelectorAll(selector)};
    }
    getBodyPromise() {
        return later(this.getBody());
    }
    getFooter() {
        const footer = this.root.querySelector('.modal-footer');
        return {0: footer, length: 1, get: () => footer};
    }
    isVisible() {
        return this.isshown;
    }
    show() {
        document.body.append(this.root);
        this.isshown = true;
        this.send('shown');
        this.send('bodyRendered');
        return later();
    }
    hide() {
        this.isshown = false;
        this.root.remove();
        this.send('hidden');
    }
    destroy() {
        this.isshown = false;
        this.root.remove();
        this.isdestroyed = true;
    }
    send(name) {
        const event = new dom.Event(`modal:${name}`, {bubbles: true, cancelable: true});
        this.root.dispatchEvent(event);
        return event;
    }
    /** Presses a button: save, cancel or delete. The dialogue closes unless the module holds it back. */
    press(name) {
        const event = this.send(name);
        if (!event.defaultPrevented && this.isshown) {
            this.hide();
        }
    }
}
const EVENTS = Object.fromEntries(['shown', 'hidden', 'destroyed', 'bodyRendered', 'outsideClick', 'hidePrevented', 'save', 'cancel', 'delete'].map((name) => [name, `modal:${name}`]));

/** A question of core/notification. Tests answer it with answer(true) or answer(false). */
const ask = (title, question, label) => new Promise((resolve, reject) => {
    seen.questions.push({title, question, label, answer: (yes) => (yes ? resolve() : reject(new dom.Event('modal:cancel')))});
});
const asking = async(title, question, label) => ask(await title, await question, await label);

/** Stand-ins for the modules of Moodle. */
const usual = () => {
    const strings = {
        // Without a component Moodle takes the text from core.
        getString: async(key, component, a) => text(key, component ?? 'core', a),
        getStrings: async(list) => list.map(({key, component, param}) => text(key, component ?? 'core', param)),
        cache_strings: () => undefined,
    };
    const notification = {
        exception: (error) => {
            seen.exceptions.push(error);
        },
        alert: async(title, message) => {
            seen.alerts.push({title: await title, message: await message});
        },
        addNotification: async({message, type = 'info'}) => {
            seen.notifications.push({message: await message, type});
        },
        confirm: (title, question, yes, no, done, cancel) => {
            asking(title, question, yes).then(done, cancel ?? (() => undefined));
        },
        saveCancel: (title, question, label, save, cancel) => {
            asking(title, question, label).then(save, cancel ?? (() => undefined));
        },
        deleteCancel: (title, question, label, save, cancel) => {
            asking(title, question, label).then(save, cancel ?? (() => undefined));
        },
        saveCancelPromise: asking,
        deleteCancelPromise: asking,
        fetchNotifications: () => undefined,
    };
    const templates = {
        renderForPromise: async(name, context) => {
            const scripts = [];
            const html = render(source(name), [{config: {wwwroot: 'https://moodle.test'}, ...context}], scripts);
            return {html, js: scripts.join('\n')};
        },
        render: async(name, context) => (await templates.renderForPromise(name, context)).html,
        renderPix: async(name) => `<i class="icon" data-icon="${name}"></i>`,
        renderPixIcon: async(name) => `<i class="icon" data-icon="${name}"></i>`,
        prefetchTemplates: () => undefined,
        runTemplateJS: () => undefined,
        getTemplates: () => undefined,
    };
    const place = (change) => (element, html) => {
        const target = typeof element === 'string' ? document.querySelector(element) : element?.[0] ?? element;
        const nodes = [...dom.parse(document, String(html)).childNodes];
        change(target, nodes);
        return nodes;
    };
    Object.assign(templates, {
        replaceNodeContents: place((target, nodes) => target.replaceChildren(...nodes)),
        replaceNode: place((target, nodes) => target.replaceWith(...nodes)),
        appendNodeContents: place((target, nodes) => target.append(...nodes)),
        prependNodeContents: place((target, nodes) => target.prepend(...nodes)),
    });
    class Pending {
        constructor(name) {
            this.name = name;
            seen.pending.push(this);
        }
        resolve() {
            seen.pending = seen.pending.filter((one) => one !== this);
        }
    }
    const save = class extends Modal {};
    const log = {debug: () => undefined, info: () => undefined, trace: () => undefined, warn: () => undefined, error: () => undefined};
    return {
        'core/ajax': {call: ajax},
        'core/str': {...strings, get_string: strings.getString, get_strings: strings.getStrings},
        'core/notification': notification,
        'core/toast': {
            add: async(message, options = {}) => {
                seen.toasts.push({message: await message, type: options.type ?? 'info'});
            },
            addToastRegion: async() => undefined,
            removeToastRegion: async() => undefined,
        },
        'core/templates': templates,
        'core/pending': {default: Pending},
        'core/config': {wwwroot: 'https://moodle.test', sesskey: 'key', contextid: 1, courseId: 2, userId: 3, sessiontimeout: 7200, language: 'en', theme: 'boost',
            contextInstanceId: 4, jsrev: 1, templaterev: 1, svgicons: true, developerdebug: true},
        'core/modal': {default: Modal},
        'core/modal_save_cancel': {default: save},
        'core/modal_delete_cancel': {default: class extends Modal {}},
        'core/modal_cancel': {default: class extends Modal {}},
        'core/modal_events': EVENTS,
        'core/log': log,
        'core/prefetch': {prefetchStrings: (component, keys) => seen.prefetched.push(...keys.map((name) => `${component}/${name}`)),
            prefetchString: (component, name) => seen.prefetched.push(`${component}/${name}`), prefetchTemplates: (names) => seen.prefetched.push(...names), prefetchTemplate: (name) => seen.prefetched.push(name)},
        'core/pubsub': {
            subscribe: (name, listener) => (seen.listeners[name] = [...seen.listeners[name] ?? [], listener]),
            publish: (name, value) => (seen.listeners[name] ?? []).forEach((listener) => listener(value)),
            unsubscribe: () => undefined,
        },
        'core/fragment': {loadFragment: (component, name, contextid, args) => reply(`${component}_${name}`, args), processCollectedJavascript: () => ''},
        'core/local/aria/focuslock': {trapFocus: (element) => seen.trapped.push(element), untrapFocus: () => seen.trapped.pop()},
        'core/copy_to_clipboard': {},
        'core/custom_interaction_events': {define: () => undefined, events: {activate: 'cie:activate', keyboardActivate: 'cie:keyboardactivate', escape: 'cie:escape', down: 'cie:down', up: 'cie:up',
            home: 'cie:home', end: 'cie:end', next: 'cie:next', previous: 'cie:previous', enter: 'cie:enter', space: 'cie:space', accessibleChange: 'cie:accessibleChange'}},
        'core_user/repository': {setUserPreference: async(name, value) => seen.preferences.push([name, value]), setUserPreferences: async(list) => list.forEach(({name, value}) => seen.preferences.push([name, value])),
            getUserPreference: async(name) => seen.preferences.findLast(([one]) => one === name)?.[1] ?? null},
        'core_course/events': {manualCompletionToggled: 'core_course:manualcompletiontoggled', stateChanged: 'core_courseformat:stateChanged'},
        'core_form/modalform': {default: class extends dom.EventTarget {
            constructor(options) {
                super();
                this.options = options;
                this.events = {FORM_SUBMITTED: 'core_form_modalform_formsubmitted', FORM_CANCELLED: 'core_form_modalform_formcancelled', LOADED: 'core_form_modalform_loaded', ERROR: 'core_form_modalform_error'};
                this.modal = new Modal(options.modalConfig ?? {}, 'form');
            }
            show() {
                return this.modal.show();
            }
            getFormNode() {
                return this.modal.root.querySelector('form');
            }
        }},
        'core_ai/policy': {default: class {
            // Moodle has both as static methods of the class.
            static async getPolicyStatus() {
                return seen.policy;
            }
            static async acceptPolicy() {
                seen.policy = true;
            }
        }, preloadPolicy: async() => undefined, getPolicyStatus: async() => seen.policy, acceptPolicy: async() => {
            seen.policy = true;
        }},
        'core_ai/policymodal': {default: Modal},
        'core/local/templates/loader': {default: {}},
        'core_filters/events': {notifyFilterContentUpdated: (nodes) => seen.filtered.push(nodes), notifyFilterContentRenderingComplete: () => undefined,
            eventTypes: {filterContentUpdated: 'core_filters/contentUpdated'}},
        'core_form/changechecker': {markFormSubmitted: (form) => seen.saved.push(form), markFormChangedFromNode: (node) => seen.changed.push(node), markFormAsDirty: (form) => seen.changed.push(form),
            resetFormDirtyState: (form) => seen.saved.push(form), markAllFormsSubmitted: () => seen.saved.push('all'), markAllFormsAsDirty: () => seen.changed.push('all'),
            disableAllChecks: () => seen.saved.push('all'), isAnyWatchedFormDirty: () => seen.changed.length > seen.saved.length, watchFormById: () => undefined, watchForm: () => undefined},
        'core_form/events': {notifyFormSubmittedByJavascript: () => undefined, notifyFieldStructureChanged: () => undefined, notifyFieldValidationFailure: () => undefined,
            notifyUploadStarted: () => undefined, notifyUploadCompleted: () => undefined, eventTypes: {}},
    };
};

const store = () => {
    const map = new Map();
    return {getItem: (key) => map.get(String(key)) ?? null, setItem: (key, value) => map.set(String(key), String(value)), removeItem: (key) => map.delete(String(key)),
        clear: () => map.clear(), key: (place) => [...map.keys()][place] ?? null, get length() {
            return map.size;
        }};
};

class Watcher {
    constructor(listener) {
        this.listener = listener;
        this.nodes = [];
    }
    observe(node, options = {}) {
        this.nodes.push({node, options});
        if (!document.observers.includes(this)) {
            document.observers.push(this);
        }
    }
    unobserve(node) {
        this.nodes = this.nodes.filter((one) => one.node !== node);
    }
    disconnect() {
        this.nodes = [];
    }
    takeRecords() {
        return [];
    }
    note() {
        return undefined;
    }
}
/** Tells its listener about changes below a node, once per turn as a browser does. The records are not filled in. */
class MutationObserver extends Watcher {
    note(changed) {
        if (!this.iswaiting && this.nodes.some(({node, options}) => node === changed || (options.subtree && node.contains(changed)))) {
            this.iswaiting = true;
            queueMicrotask(() => {
                this.iswaiting = false;
                if (this.nodes.length) {
                    this.listener([{target: changed, type: 'childList', addedNodes: [...changed.childNodes], removedNodes: []}], this);
                }
            });
        }
    }
}

let stubs = {};
let turn = 0;

/** Replaces or adds a stand-in for a module of Moodle. Names of its exports are the keys; "default" is added when missing. */
export const stub = (name, exports) => {
    stubs[name] = exports;
};

/** A new, empty page with fresh modules and a server that works. Call it at the start of each test. */
export const page = (html = '', {url = 'https://moodle.test/page.php', component = null} = {}) => {
    turn++;
    stubs = usual();
    Object.assign(seen, {signin: [], modals: [], questions: [], exceptions: [], alerts: [], notifications: [], toasts: [], pending: [], listeners: {}, trapped: [], filtered: [],
        saved: [], changed: [], beacons: [], preferences: [], policy: true, opened: [], copied: [], went: [], prefetched: []});
    Object.assign(server, {state: 'ok', list: {}, requests: []});
    const document = new dom.Document();
    const window = new dom.EventTarget();
    const address = new URL(url);
    const location = {get href() {
        return address.href;
    }, set href(value) {
        seen.went.push(String(value));
    }, assign: (value) => seen.went.push(String(value)), replace: (value) => seen.went.push(String(value)), reload: () => seen.went.push('reload'),
    get search() {
        return address.search;
    }, get hash() {
        return address.hash;
    }, set hash(value) {
        address.hash = value;
    }, origin: address.origin, pathname: address.pathname, host: address.host, hostname: address.hostname, protocol: address.protocol, toString: () => address.href};
    const frame = (run) => setTimeout(() => run(performance.now()), 0);
    const navigator = {onLine: true, language: 'en', languages: ['en'], userAgent: 'Test', platform: 'Test', maxTouchPoints: 0, webdriver: false,
        sendBeacon: (to, body) => {
            seen.beacons.push({to: String(to), body});
            return true;
        },
        clipboard: {writeText: async(value) => {
            seen.copied.push(value);
        }, readText: async() => seen.copied.at(-1) ?? ''}};
    Object.assign(window, {document, location, navigator, window, self: window, top: window, parent: window, innerWidth: 1366, innerHeight: 900, devicePixelRatio: 1, scrollX: 0, scrollY: 0,
        pageXOffset: 0, pageYOffset: 0, isSecureContext: true, name: '',
        localStorage: store(), sessionStorage: store(), fetch, requestAnimationFrame: frame, cancelAnimationFrame: clearTimeout, requestIdleCallback: frame, cancelIdleCallback: clearTimeout,
        matchMedia: (query) => Object.assign(new dom.EventTarget(), {matches: false, media: query}),
        getComputedStyle: (node) => ({getPropertyValue: (name) => node.style.getPropertyValue(name), display: node.style.display || (node.hidden ? 'none' : 'block'), color: 'rgb(0, 0, 0)',
            visibility: 'visible', direction: node.closest?.('[dir]')?.dir || 'ltr', fontSize: '16px', lineHeight: '24px'}),
        getSelection: () => ({rangeCount: 0, isCollapsed: true, toString: () => '', removeAllRanges: () => undefined, addRange: () => undefined}),
        history: {state: null, replaceState: (state, title, to) => to && (address.href = new URL(to, address).href), pushState: (state, title, to) => to && (address.href = new URL(to, address).href),
            back: () => seen.went.push('back')},
        scrollTo: () => undefined, scrollBy: () => undefined, open: (to) => seen.opened.push(String(to)), print: () => seen.opened.push('print'), confirm: () => true, alert: () => undefined,
        postMessage: (data) => window.dispatchEvent(new dom.Event('message', {data, source: window, origin: address.origin})),
        MutationObserver, ResizeObserver: class extends Watcher {}, IntersectionObserver: class extends Watcher {},
        setTimeout: (...all) => setTimeout(...all), clearTimeout: (id) => clearTimeout(id), setInterval: (...all) => setInterval(...all), clearInterval: (id) => clearInterval(id),
        console, Option: function(label = '', value = label, isdefault = false, selected = false) {
            const option = document.createElement('option');
            option.textContent = label;
            option.setAttribute('value', value);
            if (selected) {
                option.selected = true;
            }
            return option;
        },
        URL, URLSearchParams, Blob, FormData: class {
            constructor(form) {
                this.list = [];
                (form?.elements ?? []).filter((field) => field.name && !field.disabled && field.localName !== 'button' && (!['checkbox', 'radio'].includes(field.type) || field.checked))
                    .forEach((field) => this.append(field.name, field.value));
            }
            append(name, value) {
                this.list.push([name, value]);
            }
            set(name, value) {
                this.delete(name);
                this.append(name, value);
            }
            delete(name) {
                this.list = this.list.filter(([one]) => one !== name);
            }
            get(name) {
                return this.list.find(([one]) => one === name)?.[1] ?? null;
            }
            getAll(name) {
                return this.list.filter(([one]) => one === name).map(([, value]) => value);
            }
            has(name) {
                return this.get(name) !== null;
            }
            entries() {
                return this.list[Symbol.iterator]();
            }
            [Symbol.iterator]() {
                return this.entries();
            }
        },
        DOMParser: class {
            parseFromString(html) {
                const made = new dom.Document();
                made.body.append(...dom.parse(made, html).childNodes.slice());
                return made;
            }
        },
        CSS: {escape: (value) => String(value).replace(/[^\w-]/g, (sign) => '\\' + sign), supports: () => true},
        M: {cfg: {wwwroot: 'https://moodle.test', sesskey: 'key', contextid: 1, courseId: 2, userId: 3, sessiontimeout: 7200, language: 'en'}, util: {js_pending: () => undefined, js_complete: () => undefined},
            str: {}, core_formchangechecker: {set_form_submitted: () => undefined}},
        Event: dom.Event, CustomEvent: dom.Event, UIEvent: dom.UIEvent, MouseEvent: dom.UIEvent, KeyboardEvent: dom.UIEvent, PointerEvent: dom.UIEvent, InputEvent: dom.UIEvent, FocusEvent: dom.UIEvent,
        ClipboardEvent: dom.UIEvent, Node: dom.Node, Element: dom.Element, HTMLElement: dom.HTMLElement, SVGElement: dom.Element, Text: dom.Text, NodeFilter: {SHOW_ELEMENT: 1, SHOW_TEXT: 4, FILTER_ACCEPT: 1,
            FILTER_REJECT: 2, FILTER_SKIP: 3},
        HTMLInputElement: dom.Element, HTMLSelectElement: dom.Element, HTMLTextAreaElement: dom.Element, HTMLFormElement: dom.Element, DocumentFragment: dom.DocumentFragment,
    });
    window.window = window;
    document.defaultView = window;
    document.location = location;
    window.parentNode = null;
    for (const name of Object.keys(window)) {
        if (!['heard', 'name', 'parentNode', 'performance', 'setTimeout', 'clearTimeout', 'setInterval', 'clearInterval'].includes(name)) {
            Object.defineProperty(globalThis, name, {configurable: true, writable: true, value: window[name]});
        }
    }
    for (const name of ['addEventListener', 'removeEventListener', 'dispatchEvent']) {
        globalThis[name] = window[name].bind(window);
    }
    // The address can be changed by "window.location = ...".
    Object.defineProperty(window, 'location', {configurable: true, get: () => location, set: (value) => seen.went.push(String(value))});
    if (component) {
        document.body.id = component;
    }
    document.body.innerHTML = html;
    return document;
};

const OWN = join(ROOT, 'amd/src');
registerHooks({
    resolve(name, context, next) {
        const query = /\?turn=\d+$/.exec(context.parentURL ?? '')?.[0];
        if (!query) {
            return next(name, context);
        }
        const file = name.startsWith('.') ? join(dirname(fileURLToPath(context.parentURL.replace(query, ''))), name)
            : name.startsWith(COMPONENT + '/') ? join(OWN, name.slice(COMPONENT.length + 1)) : null;
        if (file && !(name in stubs)) {
            return {url: pathToFileURL(file.replace(/\.js$/, '') + '.js').href + query, format: 'module', shortCircuit: true};
        }
        if (!(name in stubs)) {
            throw new Error(`No stand-in for the module ${name}. Name one with stub('${name}', {...}) before load().`);
        }
        return {url: `stub:${name}${query}`, format: 'module', shortCircuit: true};
    },
    load(url, context, next) {
        if (url.startsWith('stub:')) {
            const name = url.slice(5).replace(/\?turn=\d+$/, '');
            const names = Object.keys(stubs[name]).filter((one) => one !== 'default');
            return {format: 'module', shortCircuit: true, source: `const own = globalThis.stubsOfMoodle(${JSON.stringify(name)});\n`
                + `export default own.default ?? own;\n` + names.map((one, place) => `const v${place} = own[${JSON.stringify(one)}];\nexport {v${place} as ${one}};`).join('\n')};
        }
        if (/\?turn=\d+$/.test(url)) {
            return {format: 'module', shortCircuit: true, source: readFileSync(fileURLToPath(url.replace(/\?turn=\d+$/, '')), 'utf8')};
        }
        return next(url, context);
    },
});
globalThis.stubsOfMoodle = (name) => stubs[name];

/** Loads a module of amd/src, for example load('local/request'). Each page() gives it a fresh state. */
export const load = (name) => import(`${pathToFileURL(join(OWN, name)).href}.js?turn=${turn}`);

/** Names of all modules in amd/src. */
export const modules = () => readdirSync(OWN, {recursive: true}).map(String).filter((name) => name.endsWith('.js')).map((name) => name.slice(0, -3)).sort();

/** Lets everything that is waiting go on: promises and timers without delay. */
export const settle = async(rounds = 12) => {
    for (let round = 0; round < rounds; round++) {
        await new Promise((resolve) => {
            setImmediate(resolve);
        });
    }
};

/** Sends an event that bubbles, as a person would cause it. */
export const send = (target, type, options = {}) => target.dispatchEvent(new dom.UIEvent(type, {bubbles: true, cancelable: true, ...options}));

/** Types into a field: replaces its value and tells the page. */
export const type = (field, value) => {
    field.focus();
    field.value = value;
    send(field, 'input');
};

/** Chooses a value and tells the page, as a <select> does. */
export const choose = (field, value) => {
    field.focus();
    field.value = value;
    send(field, 'change');
};

/** Presses a key on an element. */
export const key = (target, name, options = {}) => {
    const goes = send(target, 'keydown', {key: name, code: name, ...options});
    send(target, 'keyup', {key: name, code: name, ...options});
    return goes;
};
