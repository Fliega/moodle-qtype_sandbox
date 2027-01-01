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
 * Page for the JavaScript tests: elements, events, selectors and an HTML reader.
 *
 * It has no layout. Whatever depends on sizes, focus rules or drawing belongs in a Behat scenario.
 *
 * @module     qtype_sandbox/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const EMPTY = 'area base br col embed hr img input link meta source track wbr'.split(' ');
const SVG = 'http://www.w3.org/2000/svg';
const HTML = 'http://www.w3.org/1999/xhtml';
const NAMED = {amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00a0', hellip: '\u2026', times: '\u00d7', ndash: '\u2013', mdash: '\u2014'};

const unescape = (text) => text.replace(/&(?:#x([0-9a-f]+)|#(\d+)|(\w+));/gi, (all, hex, dec, name) => {
    if (hex || dec) {
        return String.fromCodePoint(hex ? parseInt(hex, 16) : Number(dec));
    }
    return name in NAMED ? NAMED[name] : all;
});
const escape = (text) => String(text).replace(/[&<>\u00a0]/g, (sign) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '\u00a0': '&nbsp;'}[sign]));

export class Event {
    constructor(type, options = {}) {
        this.type = type;
        this.bubbles = Boolean(options.bubbles);
        this.cancelable = Boolean(options.cancelable);
        this.composed = Boolean(options.composed);
        this.defaultPrevented = false;
        this.target = null;
        this.currentTarget = null;
        this.timeStamp = Date.now();
        this.isTrusted = false;
        for (const [name, value] of Object.entries(options)) {
            if (!(name in this)) {
                this[name] = value;
            }
        }
    }
    preventDefault() {
        if (this.cancelable) {
            this.defaultPrevented = true;
        }
    }
    stopPropagation() {
        this.isStopped = true;
    }
    stopImmediatePropagation() {
        this.isStopped = true;
        this.isEnded = true;
    }
    composedPath() {
        return this.path || [];
    }
}

/** Events with the fields that the modules read; missing ones have the value of a browser. */
export class UIEvent extends Event {
    constructor(type, options = {}) {
        super(type, options);
        const usual = {detail: 0, key: '', code: '', ctrlKey: false, shiftKey: false, altKey: false, metaKey: false, repeat: false, clientX: 0,
            clientY: 0, pageX: 0, pageY: 0, button: 0, buttons: 0, pointerId: 1, pointerType: 'mouse', isPrimary: true, relatedTarget: null,
            deltaY: 0, data: null, inputType: '', submitter: null, pressure: 0.5};
        for (const [name, value] of Object.entries(usual)) {
            if (this[name] === undefined) {
                this[name] = value;
            }
        }
    }
    getModifierState(name) {
        return Boolean(this[{Control: 'ctrlKey', Shift: 'shiftKey', Alt: 'altKey', Meta: 'metaKey'}[name]]);
    }
    getCoalescedEvents() {
        return [this];
    }
}

export class EventTarget {
    addEventListener(type, listener, options) {
        const {capture = false, once = false, signal = null} = typeof options === 'object' && options ? options : {capture: Boolean(options)};
        this.heard = this.heard || [];
        if (listener && !signal?.aborted && !this.heard.some((one) => one.type === type && one.listener === listener && one.capture === capture)) {
            const entry = {type, listener, capture, once};
            this.heard.push(entry);
            signal?.addEventListener('abort', () => this.removeEventListener(type, listener, {capture}));
        }
    }
    removeEventListener(type, listener, options) {
        const capture = typeof options === 'object' && options ? Boolean(options.capture) : Boolean(options);
        this.heard = (this.heard || []).filter((one) => one.type !== type || one.listener !== listener || one.capture !== capture);
    }
    dispatchEvent(event) {
        event.target = this;
        const path = [this];
        for (let up = this.parentNode || this.defaultView; up; up = up.parentNode || up.defaultView) {
            path.push(up);
        }
        event.path = path;
        const run = (node, capture) => {
            for (const one of [...node.heard || []]) {
                if (event.isEnded || one.type !== event.type || (capture !== null && one.capture !== capture)) {
                    continue;
                }
                if (one.once) {
                    node.removeEventListener(one.type, one.listener, one);
                }
                event.currentTarget = node;
                if (typeof one.listener === 'function') {
                    one.listener.call(node, event);
                } else {
                    one.listener.handleEvent(event);
                }
            }
        };
        for (const node of path.slice(1).reverse()) {
            if (event.isStopped) {
                break;
            }
            run(node, true);
        }
        if (!event.isStopped) {
            run(this, null);
            if (typeof this['on' + event.type] === 'function') {
                this['on' + event.type](event);
            }
        }
        for (const node of event.bubbles ? path.slice(1) : []) {
            if (event.isStopped) {
                break;
            }
            run(node, false);
        }
        event.currentTarget = null;
        return !event.defaultPrevented;
    }
}

/** The part of a selector between two combinators, as a list of conditions. */
const conditions = (part) => {
    const list = [];
    let rest = part;
    const take = (pattern, build) => {
        const found = pattern.exec(rest);
        if (found) {
            rest = rest.slice(found[0].length);
            list.push(build(...found.slice(1)));
        }
        return Boolean(found);
    };
    const compare = {
        '=': (has, value) => has === value,
        '^=': (has, value) => value !== '' && has.startsWith(value),
        '$=': (has, value) => value !== '' && has.endsWith(value),
        '*=': (has, value) => value !== '' && has.includes(value),
        '~=': (has, value) => has.split(/\s+/).includes(value),
        '|=': (has, value) => has === value || has.startsWith(value + '-'),
    };
    const states = {
        checked: (node) => (node.localName === 'option' ? node.selected : node.checked),
        disabled: (node) => node.disabled || Boolean(node.closest('fieldset[disabled]')),
        enabled: (node) => !node.disabled,
        focus: (node) => node.ownerDocument.activeElement === node,
        'focus-visible': (node) => node.ownerDocument.activeElement === node,
        'first-child': (node) => node.parentNode?.firstElementChild === node,
        'last-child': (node) => node.parentNode?.lastElementChild === node,
        empty: (node) => !node.childNodes.length,
        hover: () => false,
        required: (node) => node.hasAttribute('required'),
        invalid: (node) => !node.checkValidity(),
    };
    while (rest) {
        const known = take(/^\*/, () => () => true)
            || take(/^([a-z][\w-]*)/i, (name) => (node) => node.localName === name.toLowerCase() || node.localName === name)
            || take(/^#((?:\\.|[\w-])+)/, (id) => (node) => node.id === id.replace(/\\(.)/g, '$1'))
            || take(/^\.((?:\\.|[\w-])+)/, (name) => (node) => node.classList.contains(name.replace(/\\(.)/g, '$1')))
            || take(/^\[\s*([\w:-]+)\s*(?:([\^$*~|]?=)\s*(?:"((?:\\.|[^"\\])*)"|'((?:\\.|[^'\\])*)'|([^\]\s]*))\s*i?\s*)?\]/, (name, sign, a, b, c) => {
                const value = (a ?? b ?? c ?? '').replace(/\\(.)/g, '$1');
                return (node) => node.hasAttribute(name) && (!sign || compare[sign](node.getAttribute(name), value));
            })
            || take(/^:not\(((?:[^()]|\([^()]*\))*)\)/, (inner) => (node) => !node.matches(inner))
            || take(/^:is\(((?:[^()]|\([^()]*\))*)\)/, (inner) => (node) => node.matches(inner))
            || take(/^:has\(((?:[^()]|\([^()]*\))*)\)/, (inner) => (node) => Boolean(node.querySelector(inner)))
            || take(/^:nth-child\((\d+)\)/, (place) => (node) => node.parentNode?.children[place - 1] === node)
            || take(new RegExp('^:(' + Object.keys(states).join('|') + ')(?![\\w-])'), (name) => states[name]);
        if (!known) {
            throw new Error('Selector not supported by the test page: ' + part);
        }
    }
    return list;
};

/** Cuts at a sign that stands outside of brackets and quotes. */
const split = (text, signs) => {
    const parts = [];
    let depth = 0;
    let quote = '';
    let current = '';
    for (const sign of text) {
        if (quote) {
            quote = sign === quote ? '' : quote;
        } else if (sign === '"' || sign === "'") {
            quote = sign;
        } else if ('[('.includes(sign)) {
            depth++;
        } else if ('])'.includes(sign)) {
            depth--;
        } else if (!depth && signs.includes(sign)) {
            parts.push(current, sign);
            current = '';
            continue;
        }
        current += sign;
    }
    return [...parts, current];
};

const compiled = new Map();
const compile = (selector) => {
    if (!compiled.has(selector)) {
        compiled.set(selector, split(selector, ',').filter((part, place) => place % 2 === 0).map((one) => {
            const steps = [];
            let sign = ' ';
            for (const [place, piece] of split(one.trim(), ' >+~\n\t').entries()) {
                if (place % 2) {
                    sign = piece.trim() || sign;
                } else if (piece) {
                    steps.push({sign: steps.length || sign !== ' ' ? sign : '', scope: piece === ':scope', tests: piece === ':scope' ? [] : conditions(piece)});
                    sign = ' ';
                }
            }
            return steps;
        }));
    }
    return compiled.get(selector);
};

const follows = (node, steps, scope) => {
    const [step, before] = [steps.at(-1), steps.slice(0, -1)];
    if (step.scope ? node !== scope : !step.tests.every((test) => test(node))) {
        return false;
    }
    if (!before.length) {
        return !['>', '+', '~'].includes(step.sign) || node.parentNode === scope;
    }
    if (step.sign === '>') {
        return node.parentElement !== null && follows(node.parentElement, before, scope);
    }
    if (step.sign === '+') {
        return node.previousElementSibling !== null && follows(node.previousElementSibling, before, scope);
    }
    const next = step.sign === '~' ? 'previousElementSibling' : 'parentElement';
    for (let one = node[next]; one; one = one[next]) {
        if (follows(one, before, scope)) {
            return true;
        }
    }
    return false;
};

export class Node extends EventTarget {
    static ELEMENT_NODE = 1;
    static TEXT_NODE = 3;
    static DOCUMENT_POSITION_PRECEDING = 2;
    static DOCUMENT_POSITION_FOLLOWING = 4;
    constructor(ownerDocument) {
        super();
        // Hidden from the messages of failed assertions: Node would print the whole page, again and again, and never come to an end.
        for (const [name, value] of [['ownerDocument', ownerDocument], ['parentNode', null], ['childNodes', []]]) {
            Object.defineProperty(this, name, {value, writable: true, enumerable: false, configurable: true});
        }
    }
    get parentElement() {
        return this.parentNode?.nodeType === 1 ? this.parentNode : null;
    }
    get isConnected() {
        return this.getRootNode().nodeType === 9;
    }
    getRootNode() {
        let top = this;
        while (top.parentNode) {
            top = top.parentNode;
        }
        return top;
    }
    get children() {
        return this.childNodes.filter((node) => node.nodeType === 1);
    }
    get childElementCount() {
        return this.children.length;
    }
    get firstChild() {
        return this.childNodes[0] ?? null;
    }
    get lastChild() {
        return this.childNodes.at(-1) ?? null;
    }
    get firstElementChild() {
        return this.children[0] ?? null;
    }
    get lastElementChild() {
        return this.children.at(-1) ?? null;
    }
    beside(step, elements) {
        const all = this.parentNode ? this.parentNode[elements ? 'children' : 'childNodes'] : [];
        return all[all.indexOf(this) + step] ?? null;
    }
    get nextSibling() {
        return this.beside(1, false);
    }
    get previousSibling() {
        return this.parentNode?.firstChild === this ? null : this.beside(-1, false);
    }
    get nextElementSibling() {
        return this.nodeType === 1 ? this.beside(1, true) : null;
    }
    get previousElementSibling() {
        return this.parentNode?.firstElementChild === this ? null : this.beside(-1, true);
    }
    hasChildNodes() {
        return this.childNodes.length > 0;
    }
    insertBefore(node, before) {
        if (node.contains?.(this)) {
            throw new Error('HierarchyRequestError: a node cannot be put into itself');
        }
        for (const one of node.nodeType === 11 ? [...node.childNodes] : [node]) {
            one.remove();
            this.childNodes.splice(before ? this.childNodes.indexOf(before) : this.childNodes.length, 0, one);
            one.parentNode = this;
        }
        this.changed();
        return node;
    }
    appendChild(node) {
        return this.insertBefore(node, null);
    }
    removeChild(node) {
        if (node.parentNode !== this) {
            throw new Error('NotFoundError: the node is not a child of this node');
        }
        node.remove();
        return node;
    }
    replaceChild(node, old) {
        this.insertBefore(node, old);
        old.remove();
        return old;
    }
    remove() {
        const parent = this.parentNode;
        if (parent) {
            if (this.contains(this.ownerDocument?.activeElement)) {
                this.ownerDocument.focused = null;
            }
            parent.childNodes.splice(parent.childNodes.indexOf(this), 1);
            this.parentNode = null;
            parent.changed();
        }
    }
    changed() {
        for (const observer of this.ownerDocument?.observers ?? this.observers ?? []) {
            observer.note(this);
        }
    }
    texts(nodes) {
        return nodes.map((node) => (node instanceof Node ? node : this.ownerDocument.createTextNode(String(node))));
    }
    append(...nodes) {
        this.texts(nodes).forEach((node) => this.appendChild(node));
    }
    prepend(...nodes) {
        const first = this.firstChild;
        this.texts(nodes).forEach((node) => this.insertBefore(node, first));
    }
    before(...nodes) {
        this.texts(nodes).forEach((node) => this.parentNode.insertBefore(node, this));
    }
    after(...nodes) {
        const next = this.nextSibling;
        this.texts(nodes).forEach((node) => this.parentNode.insertBefore(node, next));
    }
    replaceWith(...nodes) {
        this.before(...nodes);
        this.remove();
    }
    replaceChildren(...nodes) {
        [...this.childNodes].forEach((node) => node.remove());
        this.append(...nodes);
    }
    contains(node) {
        for (let one = node; one; one = one.parentNode) {
            if (one === this) {
                return true;
            }
        }
        return false;
    }
    compareDocumentPosition(other) {
        const order = [];
        const walk = (node) => {
            order.push(node);
            node.childNodes.forEach(walk);
        };
        walk(this.getRootNode());
        return order.indexOf(other) > order.indexOf(this) ? 4 : 2;
    }
    get textContent() {
        return this.childNodes.map((node) => node.textContent).join('');
    }
    set textContent(text) {
        this.replaceChildren(...text === null || text === '' ? [] : [String(text)]);
    }
    querySelectorAll(selector) {
        const found = [];
        const steps = compile(selector);
        const walk = (node) => node.children.forEach((child) => {
            if (steps.some((one) => follows(child, one, this))) {
                found.push(child);
            }
            walk(child);
        });
        walk(this);
        return found;
    }
    querySelector(selector) {
        return this.querySelectorAll(selector)[0] ?? null;
    }
    getElementsByClassName(name) {
        return this.querySelectorAll('.' + name);
    }
    getElementsByTagName(name) {
        return this.querySelectorAll(name);
    }
    cloneNode(deep = false) {
        const copy = this.copy();
        if (deep) {
            this.childNodes.forEach((node) => copy.appendChild(node.cloneNode(true)));
        }
        return copy;
    }
    normalize() {
        return undefined;
    }
}

export class Text extends Node {
    nodeType = 3;
    nodeName = '#text';
    constructor(ownerDocument, data) {
        super(ownerDocument);
        this.data = data;
    }
    get textContent() {
        return this.data;
    }
    set textContent(text) {
        this.data = String(text);
        this.changed();
    }
    get nodeValue() {
        return this.data;
    }
    set nodeValue(text) {
        this.textContent = text;
    }
    get length() {
        return this.data.length;
    }
    get outerHTML() {
        return escape(this.data);
    }
    copy() {
        return new Text(this.ownerDocument, this.data);
    }
}

export class DocumentFragment extends Node {
    nodeType = 11;
    nodeName = '#document-fragment';
    copy() {
        return new DocumentFragment(this.ownerDocument);
    }
}

const kebab = (name) => name.replace(/[A-Z]/g, (sign) => '-' + sign.toLowerCase());

const styles = (element) => {
    const values = {};
    const read = () => {
        for (const name of Object.keys(values)) {
            delete values[name];
        }
        for (const part of (element.getAttribute('style') || '').split(';')) {
            const [name, ...value] = part.split(':');
            if (value.length) {
                values[name.trim()] = value.join(':').trim();
            }
        }
    };
    const write = () => {
        element.attributes.set('style', Object.entries(values).map(([name, value]) => `${name}: ${value};`).join(' '));
    };
    const methods = {
        setProperty: (name, value) => {
            read();
            values[name] = String(value);
            write();
        },
        removeProperty: (name) => {
            read();
            delete values[name];
            write();
        },
        getPropertyValue: (name) => {
            read();
            return values[name] ?? '';
        },
    };
    return new Proxy(methods, {
        get: (target, name) => {
            if (name in target || typeof name === 'symbol') {
                return target[name];
            }
            return name === 'cssText' ? element.getAttribute('style') ?? '' : target.getPropertyValue(kebab(name));
        },
        set: (target, name, value) => {
            if (name === 'cssText') {
                element.setAttribute('style', value);
            } else if (value === '' || value === null) {
                target.removeProperty(kebab(name));
            } else {
                target.setProperty(kebab(name), value);
            }
            return true;
        },
    });
};

export class Element extends Node {
    nodeType = 1;
    constructor(ownerDocument, name, namespaceURI = HTML) {
        super(ownerDocument);
        this.localName = namespaceURI === HTML ? name.toLowerCase() : name;
        this.namespaceURI = namespaceURI;
        this.attributes = new Map();
        this.style = styles(this);
        const list = () => (this.getAttribute('class') || '').split(/\s+/).filter(Boolean);
        const store = (names) => this.setAttribute('class', [...new Set(names)].join(' '));
        this.classList = {
            contains: (one) => list().includes(one),
            add: (...names) => store([...list(), ...names]),
            remove: (...names) => store(list().filter((one) => !names.includes(one))),
            toggle: (one, force = !list().includes(one)) => {
                store(force ? [...list(), one] : list().filter((other) => other !== one));
                return Boolean(force);
            },
            replace: (old, one) => store(list().map((other) => (other === old ? one : other))),
            [Symbol.iterator]: () => list()[Symbol.iterator](),
            get length() {
                return list().length;
            },
            item: (place) => list()[place] ?? null,
        };
        // Names by their place, as in classList[1].
        for (let place = 0; place < 12; place++) {
            Object.defineProperty(this.classList, place, {get: () => list()[place]});
        }
        this.dataset = new Proxy({}, {
            get: (target, one) => (typeof one === 'symbol' ? undefined : this.getAttribute('data-' + kebab(one)) ?? undefined),
            set: (target, one, value) => {
                this.setAttribute('data-' + kebab(one), value);
                return true;
            },
            has: (target, one) => this.hasAttribute('data-' + kebab(String(one))),
            deleteProperty: (target, one) => {
                this.removeAttribute('data-' + kebab(one));
                return true;
            },
            ownKeys: () => [...this.attributes.keys()].filter((one) => one.startsWith('data-'))
                .map((one) => one.slice(5).replace(/-([a-z])/g, (all, sign) => sign.toUpperCase())),
            getOwnPropertyDescriptor: (target, one) => ({enumerable: true, configurable: true, value: this.getAttribute('data-' + kebab(one))}),
        });
    }
    get tagName() {
        return this.namespaceURI === HTML ? this.localName.toUpperCase() : this.localName;
    }
    get nodeName() {
        return this.tagName;
    }
    getAttribute(name) {
        return this.attributes.get(name) ?? null;
    }
    getAttributeNames() {
        return [...this.attributes.keys()];
    }
    setAttribute(name, value) {
        this.attributes.set(name, String(value));
        this.changed();
    }
    setAttributeNS(space, name, value) {
        this.setAttribute(name, value);
    }
    removeAttribute(name) {
        this.attributes.delete(name);
        this.changed();
    }
    hasAttribute(name) {
        return this.attributes.has(name);
    }
    toggleAttribute(name, force = !this.hasAttribute(name)) {
        if (force) {
            this.setAttribute(name, '');
        } else {
            this.removeAttribute(name);
        }
        return force;
    }
    matches(selector) {
        return compile(selector).some((steps) => follows(this, steps, null));
    }
    closest(selector) {
        for (let node = this; node; node = node.parentElement) {
            if (node.matches(selector)) {
                return node;
            }
        }
        return null;
    }
    get innerHTML() {
        return (this.content ?? this).childNodes.map((node) => node.outerHTML).join('');
    }
    set innerHTML(html) {
        (this.content ?? this).replaceChildren(...parse(this.ownerDocument, String(html), this.namespaceURI).childNodes.slice());
    }
    get outerHTML() {
        const attributes = [...this.attributes].map(([name, value]) => ` ${name}="${escape(value).replace(/"/g, '&quot;')}"`).join('');
        return `<${this.localName}${attributes}>` + (EMPTY.includes(this.localName) ? '' : `${this.innerHTML}</${this.localName}>`);
    }
    set outerHTML(html) {
        this.replaceWith(...parse(this.ownerDocument, String(html)).childNodes.slice());
    }
    get innerText() {
        return this.textContent;
    }
    set innerText(text) {
        this.textContent = text;
    }
    insertAdjacentElement(place, node) {
        ({beforebegin: () => this.before(node), afterbegin: () => this.prepend(node), beforeend: () => this.append(node), afterend: () => this.after(node)})[place]();
        return node;
    }
    insertAdjacentHTML(place, html) {
        this.insertAdjacentElement(place, parse(this.ownerDocument, html));
    }
    insertAdjacentText(place, text) {
        this.insertAdjacentElement(place, this.ownerDocument.createTextNode(text));
    }
    copy() {
        const copy = this.ownerDocument.createElementNS(this.namespaceURI, this.localName);
        this.attributes.forEach((value, name) => copy.attributes.set(name, value));
        if (this.content) {
            copy.content = this.content.cloneNode(true);
        }
        return copy;
    }

    // Forms.
    get form() {
        return this.closest('form') ?? (this.hasAttribute('form') ? this.ownerDocument.getElementById(this.getAttribute('form')) : null);
    }
    get elements() {
        const all = this.querySelectorAll('input, select, textarea, button, fieldset, output');
        all.forEach((field) => {
            if (field.name && !(field.name in all)) {
                // Radio buttons with one name are a list whose value is that of the chosen one, as in a browser.
                const same = field.type === 'radio' ? all.filter((one) => one.type === 'radio' && one.name === field.name) : [];
                all[field.name] = same.length < 2 ? field : Object.defineProperty(same, 'value', {
                    get: () => same.find((one) => one.checked)?.value ?? '',
                    set: (value) => same.forEach((one) => {
                        one.checked = one.value === String(value);
                    }),
                });
            }
        });
        all.namedItem = (name) => all.find((field) => field.name === name || field.id === name) ?? null;
        return all;
    }
    get options() {
        // As in a browser, "options.length = 0" empties the menu.
        return new Proxy(this.querySelectorAll('option'), {set: (list, name, value) => {
            if (name === 'length') {
                list.slice(value).forEach((option) => option.remove());
            }
            list[name] = value;
            return true;
        }});
    }
    add(option) {
        this.append(option);
        if (option.chosen) {
            option.selected = true;
        }
    }
    get selectedOptions() {
        return this.options.filter((option) => option.selected);
    }
    get selectedIndex() {
        return this.options.findIndex((option) => option.selected);
    }
    set selectedIndex(place) {
        this.options.forEach((option, index) => {
            option.chosen = index === place;
        });
    }
    get selected() {
        const select = this.closest('select');
        const options = select?.options ?? [];
        if (options.some((option) => option.chosen !== undefined)) {
            return Boolean(this.chosen);
        }
        const marked = options.filter((option) => option.hasAttribute('selected'));
        return select?.multiple || marked.length ? marked.includes(this) : options.find((option) => !option.disabled) === this;
    }
    set selected(on) {
        if (!this.closest('select')) {
            this.chosen = Boolean(on);
            return;
        }
        const options = this.closest('select').options;
        const now = options.map((option) => option.selected);
        options.forEach((option, index) => {
            option.chosen = this.closest('select').multiple ? now[index] : false;
        });
        this.chosen = Boolean(on);
    }
    get value() {
        switch (this.localName) {
            case 'select':
                return this.selectedOptions[0]?.value ?? '';
            case 'option':
                return this.getAttribute('value') ?? this.textContent.trim();
            case 'textarea':
                return this.typed ?? this.textContent;
            case 'input':
                return this.typed ?? this.getAttribute('value') ?? (['checkbox', 'radio'].includes(this.type) ? 'on' : '');
            default:
                return this.typed ?? this.getAttribute('value') ?? '';
        }
    }
    set value(value) {
        if (this.localName === 'select') {
            this.options.forEach((option) => {
                option.chosen = option.value === String(value);
            });
        } else if (['option', 'li', 'button'].includes(this.localName)) {
            this.setAttribute('value', value);
        } else {
            this.typed = value === null ? '' : String(value);
        }
    }
    get defaultValue() {
        return this.localName === 'textarea' ? this.textContent : this.getAttribute('value') ?? '';
    }
    get valueAsNumber() {
        return this.value === '' ? NaN : Number(this.value);
    }
    /** The state the page came with. */
    get defaultChecked() {
        return this.hasAttribute('checked');
    }

    /** Tables: new head, body and rows. */
    createTHead() {
        return this.querySelector('thead') ?? this.appendChild(this.ownerDocument.createElement('thead'));
    }

    createTBody() {
        return this.appendChild(this.ownerDocument.createElement('tbody'));
    }

    insertRow() {
        return this.appendChild(this.ownerDocument.createElement('tr'));
    }

    get checked() {
        return this.ticked ?? this.hasAttribute('checked');
    }
    set checked(on) {
        this.ticked = Boolean(on);
        if (on && this.type === 'radio') {
            (this.form ?? this.ownerDocument).querySelectorAll('input[type="radio"]').forEach((other) => {
                if (other !== this && other.name === this.name) {
                    other.ticked = false;
                }
            });
        }
    }
    checkValidity() {
        return !this.fault && !(this.hasAttribute('required') && !this.disabled && this.value.trim() === '')
            && (this.localName !== 'form' || this.elements.every((field) => field.checkValidity()));
    }
    reportValidity() {
        return this.checkValidity();
    }
    setCustomValidity(text) {
        this.fault = text;
    }
    select() {
        this.setSelectionRange(0, this.value.length);
        this.focus();
    }
    setSelectionRange(start, end) {
        this.selectionStart = start;
        this.selectionEnd = end;
    }
    setRangeText(text, start = this.selectionStart ?? 0, end = this.selectionEnd ?? 0) {
        this.value = this.value.slice(0, start) + text + this.value.slice(end);
    }
    reset() {
        this.elements.forEach((field) => {
            field.typed = undefined;
            field.ticked = undefined;
            field.options.forEach((option) => {
                option.chosen = undefined;
            });
        });
        this.dispatchEvent(new Event('reset', {bubbles: true}));
    }
    submit() {
        this.ownerDocument.submitted.push(this);
    }
    requestSubmit(submitter = null) {
        if (this.dispatchEvent(new UIEvent('submit', {bubbles: true, cancelable: true, submitter}))) {
            this.submit();
        }
    }

    // People.
    focus() {
        const page = this.ownerDocument;
        if (page.activeElement === this || this.disabled || !this.isConnected) {
            return;
        }
        page.activeElement?.blur();
        page.focused = this;
        this.dispatchEvent(new UIEvent('focus'));
        this.dispatchEvent(new UIEvent('focusin', {bubbles: true}));
    }
    blur() {
        const page = this.ownerDocument;
        if (page.focused === this) {
            page.focused = null;
            this.dispatchEvent(new UIEvent('blur'));
            this.dispatchEvent(new UIEvent('focusout', {bubbles: true}));
        }
    }
    /** A click with what a browser does afterwards: ticks boxes, opens details and submits forms. */
    click() {
        if (this.disabled || this.closest('fieldset[disabled]')) {
            return;
        }
        const box = this.localName === 'input' && ['checkbox', 'radio'].includes(this.type);
        const before = this.checked;
        if (box) {
            this.checked = this.type === 'radio' || !before;
        }
        const goes = this.dispatchEvent(new UIEvent('click', {bubbles: true, cancelable: true, detail: 1}));
        if (!goes) {
            if (box) {
                this.ticked = before;
            }
            return;
        }
        if (box && this.checked !== before) {
            this.dispatchEvent(new UIEvent('input', {bubbles: true}));
            this.dispatchEvent(new UIEvent('change', {bubbles: true}));
        } else if (this.localName === 'summary' && this.parentElement?.localName === 'details') {
            this.parentElement.open = !this.parentElement.open;
            this.parentElement.dispatchEvent(new Event('toggle'));
        } else if (this.localName === 'label') {
            (this.hasAttribute('for') ? this.ownerDocument.getElementById(this.getAttribute('for')) : this.querySelector('input, select, textarea'))?.click();
        } else if (this.form && (this.localName === 'button' ? (this.getAttribute('type') || 'submit') === 'submit' : this.localName === 'input' && this.type === 'submit')) {
            this.form.requestSubmit(this);
        } else if (this.localName === 'a' && this.hasAttribute('href')) {
            this.ownerDocument.followed.push(this.getAttribute('href'));
        }
    }

    // Layout: everything has the size 0 unless a test sets "box".
    getBoundingClientRect() {
        const {x = 0, y = 0, width = 0, height = 0} = this.box ?? {};
        return {x, y, width, height, left: x, top: y, right: x + width, bottom: y + height};
    }
    getClientRects() {
        return this.isConnected && !this.closest('[hidden], .hidden, .d-none') ? [this.getBoundingClientRect()] : [];
    }
    checkVisibility() {
        return this.getClientRects().length > 0;
    }
    get offsetWidth() {
        return this.box?.width ?? 0;
    }
    get offsetHeight() {
        return this.box?.height ?? 0;
    }
    get clientWidth() {
        return this.offsetWidth;
    }
    get clientHeight() {
        return this.offsetHeight;
    }
    get offsetParent() {
        return this.getClientRects().length ? this.parentElement : null;
    }
    scrollIntoView() {
        this.ownerDocument.scrolled.push(this);
    }
    scrollTo(options, y) {
        this.scrollTop = typeof options === 'object' ? options.top : y;
    }
    setPointerCapture(id) {
        this.captured = id;
    }
    releasePointerCapture() {
        this.captured = null;
    }
    hasPointerCapture(id) {
        return this.captured === id;
    }
    getContext() {
        const calls = this.drawn = this.drawn ?? [];
        return this.brush = this.brush ?? new Proxy({canvas: this}, {
            get: (target, name) => {
                if (name in target) {
                    return target[name];
                }
                if (name === 'measureText') {
                    return (text) => ({width: 7 * String(text).length});
                }
                return (...values) => {
                    calls.push([name, ...values]);
                    return {addColorStop: () => undefined, data: new Uint8ClampedArray(4)};
                };
            },
        });
    }
    showModal() {
        this.open = true;
    }
    show() {
        this.open = true;
    }
    close(result) {
        this.open = false;
        this.returnValue = result;
        this.dispatchEvent(new Event('close'));
    }
    play() {
        this.paused = false;
        this.dispatchEvent(new Event('play'));
        return Promise.resolve();
    }
    pause() {
        this.paused = true;
        this.dispatchEvent(new Event('pause'));
    }
    animate() {
        return {finished: Promise.resolve(), cancel: () => undefined, onfinish: null};
    }
}

// Properties that only mirror an attribute.
for (const [property, attribute = property.toLowerCase()] of [['id'], ['className', 'class'], ['name'], ['href'], ['src'], ['title'], ['alt'], ['placeholder'], ['role'],
    ['lang'], ['dir'], ['htmlFor', 'for'], ['action'], ['method'], ['target'], ['rel'], ['min'], ['max'], ['step'], ['accept'], ['download'], ['label'], ['pattern'],
    ['ariaLabel', 'aria-label'], ['ariaExpanded', 'aria-expanded'], ['ariaPressed', 'aria-pressed'], ['ariaHidden', 'aria-hidden'], ['ariaBusy', 'aria-busy']]) {
    Object.defineProperty(Element.prototype, property, {
        configurable: true,
        get() {
            return this.getAttribute(attribute) ?? (attribute.startsWith('aria-') ? null : '');
        },
        set(value) {
            this.setAttribute(attribute, value);
        },
    });
}
for (const [property, attribute = property.toLowerCase()] of [['disabled'], ['hidden'], ['required'], ['readOnly'], ['multiple'], ['open'], ['draggable'], ['inert'], ['controls'], ['autofocus']]) {
    Object.defineProperty(Element.prototype, property, {
        configurable: true,
        get() {
            return this.hasAttribute(attribute) && this.getAttribute(attribute) !== 'false';
        },
        set(value) {
            this.toggleAttribute(attribute, Boolean(value));
        },
    });
}
Object.defineProperty(Element.prototype, 'type', {
    configurable: true,
    get() {
        return this.getAttribute('type') ?? {input: 'text', button: 'submit', textarea: 'textarea', select: 'select-one'}[this.localName] ?? '';
    },
    set(value) {
        this.setAttribute('type', value);
    },
});
for (const [property, attribute] of [['tabIndex', 'tabindex'], ['maxLength', 'maxlength'], ['width', 'width'], ['height', 'height'], ['colSpan', 'colspan']]) {
    Object.defineProperty(Element.prototype, property, {
        configurable: true,
        get() {
            return this.hasAttribute(attribute) ? Number(this.getAttribute(attribute)) : property === 'tabIndex' || property === 'maxLength' ? -1 : 0;
        },
        set(value) {
            this.setAttribute(attribute, value);
        },
    });
}
export const HTMLElement = Element;

/** Reads HTML as templates and web services write it: closed tags, quoted or plain attributes. */
export function parse(page, html, space = HTML) {
    const root = new DocumentFragment(page);
    let place = root;
    const pattern = /<!--[\s\S]*?-->|<!doctype[^>]*>|<\/([\w:-]+)\s*>|<([a-z][\w:-]*)((?:\s+[^\s=>/"']+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>"']+))?|\s*\/(?!>)|\s+)*)\s*(\/?)>/gi;
    let last = 0;
    const text = (until) => {
        if (until > last) {
            place.appendChild(new Text(page, unescape(html.slice(last, until))));
        }
    };
    for (let tag = pattern.exec(html); tag; tag = pattern.exec(html)) {
        text(tag.index);
        last = pattern.lastIndex;
        const [, closes, opens, attributes, isshort] = tag;
        if (closes) {
            let node = place;
            while (node !== root && node.localName?.toLowerCase() !== closes.toLowerCase() && node.host?.localName !== closes.toLowerCase()) {
                node = node.parentNode ?? node.host?.parentNode ?? root;
            }
            if (node !== root) {
                place = node.host ? node.host.parentNode : node.parentNode;
            }
        } else if (opens) {
            const inside = opens.toLowerCase() === 'svg' || (place.namespaceURI === SVG && place.localName !== 'foreignObject') ? SVG : place === root ? space : HTML;
            const node = page.createElementNS(inside, opens);
            for (const [, name, a, b, c] of attributes.matchAll(/([^\s=>/"']+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>"']+)))?/g)) {
                node.attributes.set(name, unescape(a ?? b ?? c ?? ''));
            }
            place.appendChild(node);
            if (['script', 'style', 'textarea', 'title'].includes(node.localName)) {
                const end = html.toLowerCase().indexOf('</' + node.localName, last);
                const raw = html.slice(last, end < 0 ? html.length : end);
                node.appendChild(new Text(page, ['textarea', 'title'].includes(node.localName) ? unescape(raw) : raw));
                last = end < 0 ? html.length : html.indexOf('>', end) + 1;
                pattern.lastIndex = last;
            } else if (!isshort && !EMPTY.includes(node.localName)) {
                place = node.content ?? node;
            } else if (isshort && inside === HTML && !EMPTY.includes(node.localName)) {
                place = node.content ?? node;
            }
        }
    }
    text(html.length);
    return root;
}

export class Document extends Node {
    nodeType = 9;
    nodeName = '#document';
    constructor() {
        super(null);
        Object.assign(this, {observers: [], focused: null, submitted: [], followed: [], scrolled: [], title: '', cookie: '', visibilityState: 'visible',
            readyState: 'complete', fullscreenElement: null, commands: []});
        this.documentElement = this.appendChild(this.createElement('html'));
        this.head = this.documentElement.appendChild(this.createElement('head'));
        this.body = this.documentElement.appendChild(this.createElement('body'));
    }
    get hidden() {
        return this.visibilityState === 'hidden';
    }
    get activeElement() {
        return this.focused ?? this.body;
    }
    createElement(name) {
        return this.createElementNS(HTML, name);
    }
    createElementNS(space, name) {
        const element = new Element(this, name, space);
        if (element.localName === 'template') {
            element.content = new DocumentFragment(this);
            element.content.host = element;
        }
        return element;
    }
    createTextNode(text) {
        return new Text(this, String(text));
    }
    createDocumentFragment() {
        return new DocumentFragment(this);
    }
    createTreeWalker(root, what = 0xFFFFFFFF, filter = null) {
        const accept = typeof filter === 'function' ? filter : filter?.acceptNode ?? (() => 1);
        const nodes = [];
        const walk = (node) => node.childNodes.forEach((child) => {
            const isasked = (what & 1 && child.nodeType === 1) || (what & 4 && child.nodeType === 3);
            const answer = isasked ? accept(child) : 3;
            if (answer === 1) {
                nodes.push(child);
            }
            if (answer !== 2) {
                walk(child);
            }
        });
        walk(root);
        const walker = {currentNode: root, nextNode: () => {
            const next = nodes.shift() ?? null;
            walker.currentNode = next ?? walker.currentNode;
            return next;
        }};
        return walker;
    }
    getElementById(id) {
        const find = (node) => {
            for (const child of node.children) {
                const found = child.id === id ? child : find(child);
                if (found) {
                    return found;
                }
            }
            return null;
        };
        return find(this);
    }
    importNode(node, deep) {
        return node.cloneNode(deep);
    }
    adoptNode(node) {
        node.remove();
        return node;
    }
    execCommand(name, ui, value) {
        this.commands.push([name, value]);
        return true;
    }
    hasFocus() {
        return this.visibilityState === 'visible';
    }
    exitFullscreen() {
        this.fullscreenElement = null;
        return Promise.resolve();
    }
}
