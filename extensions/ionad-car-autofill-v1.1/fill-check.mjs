import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

class Element {
    constructor(name, value = '') {
        this.name = name;
        this.id = name;
        this.value = value;
        this.tagName = name.endsWith('Select') ? 'SELECT' : 'INPUT';
        this.type = 'text';
        this.disabled = false;
        this.hidden = false;
        this.dataset = {};
        this.options = [];
        this.selectedOptions = [];
        this.checked = false;
        this.parentElement = null;
    }

    dispatchEvent() {}

    click() {
        this.checked = this.type === 'checkbox' ? !this.checked : true;
    }

    getClientRects() {
        return this.hidden ? [] : [{}];
    }
}

function page(fields) {
    const elements = fields.map(([name, value]) => new Element(name, value));
    const document = {
        querySelectorAll() {
            return elements;
        },
        querySelector() {
            return null;
        },
    };
    const context = createContext({
        window: {},
        document,
        location: { pathname: '/car' },
        getComputedStyle: () => ({ visibility: 'visible' }),
        CSS: { escape: (value) => value },
        Event: class Event {},
        HTMLInputElement: class HTMLInputElement {},
        HTMLTextAreaElement: class HTMLTextAreaElement {},
        chrome: { runtime: { onMessage: { addListener() {} } } },
    });
    const source = readFileSync(new URL('./content.js', import.meta.url), 'utf8')
        .replace('chrome.runtime.onMessage.addListener', 'globalThis.__ionadFill = process; chrome.runtime.onMessage.addListener');
    runInContext(source, context);

    return {
        fill(quote, replace = false) {
            return context.__ionadFill(quote, replace);
        },
        value(name) {
            return elements.find((element) => element.name === name)?.value;
        },
    };
}

const quote = {
    vehicleRegistration: 'DEV24 JNY',
    car_usage: 'Social use only',
    firstName: 'Development',
    manual: [
        { field: 'No claims bonus', source: '5', reason: 'Ionad Car Autofill has no no-claims control in its field map.', status: 'unverified' },
        { field: 'Claims', source: 'No answer', reason: 'Eòlas has no claim description.', status: 'unanswered' },
    ],
};

test('an empty field is filled and a different field is left unchanged', () => {
    const form = page([
        ['vehicleRegistration', ''],
        ['firstName', 'Someone else'],
        ['licenceNumber', ''],
    ]);
    const usage = new Element('car_usageSelect', '');
    usage.name = 'car_usage';
    usage.tagName = 'SELECT';
    usage.options = [{ value: '05NN', textContent: 'Social use only', disabled: false }];

    const result = JSON.parse(JSON.stringify(form.fill(quote)));

    assert.deepEqual(result.filled, ['vehicleRegistration']);
    assert.equal(form.value('vehicleRegistration'), 'DEV24 JNY');
    assert.equal(result.conflicts[0].name, 'firstName');
    assert.equal(form.value('firstName'), 'Someone else');
    assert.match(result.review[0], /licenceNumber/);
    assert.match(result.unverified[0], /No claims bonus/);
    assert.match(result.noAnswer.join('\n'), /Claims/);
});

test('a second fill without replacement still keeps the cached answer off a different field', () => {
    const form = page([['vehicleRegistration', 'OLD1']]);
    const first = form.fill({ ...quote, quoteVersion: 1 });
    assert.equal(first.conflicts[0].current, 'OLD1');
    assert.equal(form.value('vehicleRegistration'), 'OLD1');
    form.fill({ ...quote, vehicleRegistration: 'NEW24 CAR', quoteVersion: 2 }, true);
    assert.equal(form.value('vehicleRegistration'), 'NEW24 CAR');
});

test('a claims No selects the false radio and garage is not chosen for overnight parking', () => {
    const claims = new Element('proposerHasClaims-false', '');
    claims.name = 'proposerHasClaims';
    claims.type = 'radio';
    claims.value = 'false';
    const night = new Element('carNightLocation', '');
    night.tagName = 'SELECT';
    night.options = [
        { value: '4', textContent: 'Drive', disabled: false },
        { value: '10', textContent: 'Locked garage', disabled: false },
    ];
    const household = new Element('carsAtHouseholdDropdown', '');
    household.name = 'carsAtHouseholdDropdown';
    household.tagName = 'SELECT';
    household.options = [{ value: '2', textContent: '2', disabled: false }];
    const occupation = new Element('proposerJobTitle', '');
    occupation.tagName = 'SELECT';
    occupation.options = [
        { value: 'Administrator', textContent: 'Administrator', disabled: false },
        { value: 'Office Manager', textContent: 'Office Manager', disabled: false },
    ];
    const elements = [claims, night, household, occupation];
    const document = {
        querySelectorAll: () => elements,
        querySelector: () => null,
    };
    const context = createContext({
        window: {},
        document,
        location: { pathname: '/car-storage' },
        getComputedStyle: () => ({ visibility: 'visible' }),
        CSS: { escape: (value) => value },
        Event: class Event {},
        HTMLInputElement: class HTMLInputElement {},
        HTMLTextAreaElement: class HTMLTextAreaElement {},
        chrome: { runtime: { onMessage: { addListener() {} } } },
    });
    const source = readFileSync(new URL('./content.js', import.meta.url), 'utf8')
        .replace('chrome.runtime.onMessage.addListener', 'globalThis.__ionadFill = process; chrome.runtime.onMessage.addListener');
    runInContext(source, context);
    const result = context.__ionadFill({
        proposerHasClaims: 'No',
        carNightLocation: 'garage',
        carsAtHousehold: 2,
        proposerJobTitle: '225',
        occupationDescription: 'Office Manager',
    }, false);
    assert.equal(claims.checked, true);
    assert.equal(night.value, '');
    assert.equal(household.value, '2');
    assert.equal(occupation.value, 'Office Manager');
    assert.match(result.optionNotFound.join('\n'), /carNightLocation/);
    assert.match(result.optionNotFound.join('\n'), /Candidates:/);
});

test('ERS labels are filled and another site is left unchanged', () => {
    class Node {
        constructor(className, text = '') {
            this.className = className;
            this.classList = { contains: (name) => className.split(' ').includes(name) };
            this.textContent = text;
            this.children = [];
            this.parentElement = null;
            this.previousElementSibling = null;
            this.value = '';
            this.type = 'text';
            this.tagName = 'DIV';
            this.disabled = false;
            this.dataset = {};
        }

        append(child) {
            child.parentElement = this;
            child.previousElementSibling = this.children.at(-1) || null;
            this.children.push(child);

            return child;
        }

        querySelector(selector) {
            if (selector.includes(',')) {
                const tags = selector.split(',');
                const walk = (node) => {
                    for (const child of node.children || []) {
                        if (tags.includes(String(child.tagName || '').toLowerCase())) {
                            return child;
                        }
                        const found = walk(child);
                        if (found) {
                            return found;
                        }
                    }

                    return null;
                };

                return walk(this);
            }
            const name = selector.replace('.', '');
            return this.children.find((child) => child.classList.contains(name))
                || this.children.flatMap((child) => child.children || []).find((child) => child.classList?.contains(name))
                || null;
        }

        closest(selector) {
            const name = selector.replace('.', '');
            let node = this;

            while (node) {
                if (node.classList?.contains(name)) {
                    return node;
                }
                node = node.parentElement;
            }

            return null;
        }

        getClientRects() {
            return [{}];
        }

        dispatchEvent() {}
    }

    const heading = new Node('nzade-b', 'Vehicle Details');
    const box = new Node('nzap-b');
    const label = new Node('nzap-f', 'Registration Number');
    const input = new Node('nzawe-a');
    input.tagName = 'INPUT';
    box.append(label);
    box.append(input);
    const section = new Node('section');
    section.append(heading);
    section.append(box);
    const document = {
        querySelectorAll(selector) {
            return selector === '.nzap-f' ? [label] : [];
        },
        querySelector() {
            return null;
        },
    };
    const context = createContext({
        window: {},
        document,
        location: { hostname: 'etrade.ers.com', pathname: '/' },
        getComputedStyle: () => ({ visibility: 'visible' }),
        CSS: { escape: (value) => value },
        Event: class Event {},
        HTMLInputElement: class HTMLInputElement {},
        HTMLTextAreaElement: class HTMLTextAreaElement {},
        HTMLSelectElement: class HTMLSelectElement {},
        chrome: { runtime: { onMessage: { addListener() {} } } },
    });
    const source = readFileSync(new URL('./content.js', import.meta.url), 'utf8')
        .replace('chrome.runtime.onMessage.addListener', 'globalThis.__ionadErs = processErs; chrome.runtime.onMessage.addListener');
    runInContext(source, context);
    const filled = JSON.parse(JSON.stringify(context.__ionadErs({
        ers: { fields: [
            { section: 'Vehicle Details', label: 'Registration Number', value: 'DEV24 JNY' },
            { section: 'Vehicle Details', label: 'Value', value: '600' },
        ] },
    }, false)));
    assert.equal(input.value, 'DEV24 JNY');
    assert.deepEqual(filled.filled, ['Registration Number']);
    const blocked = JSON.parse(JSON.stringify(context.__ionadErs({ ers: { fields: [{ section: 'Vehicle Details', label: 'Registration Number', value: 'DEV24 JNY' }] } }, false)));
    context.location = { hostname: 'www.comparethemarket.com', pathname: '/' };
    const elsewhere = createContext({
        window: {},
        document,
        location: { hostname: 'www.comparethemarket.com', pathname: '/' },
        getComputedStyle: () => ({ visibility: 'visible' }),
        CSS: { escape: (value) => value },
        Event: class Event {},
        HTMLInputElement: class HTMLInputElement {},
        HTMLTextAreaElement: class HTMLTextAreaElement {},
        HTMLSelectElement: class HTMLSelectElement {},
        chrome: { runtime: { onMessage: { addListener() {} } } },
    });
    runInContext(source, elsewhere);
    const refused = JSON.parse(JSON.stringify(elsewhere.__ionadErs({ ers: { fields: [{ label: 'Registration Number', value: 'OTHER1' }] } }, false)));
    assert.equal(input.value, 'DEV24 JNY');
    assert.match(refused.unsupported[0], /etrade\.ers\.com/);
    assert.equal(blocked.matching[0], 'Registration Number');
});

test('the same answer is counted as already matching', () => {
    const form = page([['vehicleRegistration', 'DEV24 JNY']]);
    const result = JSON.parse(JSON.stringify(form.fill(quote)));
    assert.deepEqual(result.matching, ['vehicleRegistration']);
    assert.deepEqual(result.filled, []);
});
