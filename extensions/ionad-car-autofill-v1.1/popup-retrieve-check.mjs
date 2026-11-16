import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

function element(id) {
    const listeners = {};

    return {
        id,
        value: '',
        textContent: '',
        hidden: false,
        disabled: false,
        className: '',
        type: id === 'ionadCode' ? 'password' : 'text',
        files: [],
        addEventListener(type, handler) {
            listeners[type] = handler;
        },
        setAttribute() {},
        click() {},
        async dispatch(type) {
            await listeners[type]?.();
        },
    };
}

test('a pasted code is redeemed from the installed Eòlas address', async () => {
    const ids = ['status', 'ionadCode', 'retrieveBtn', 'apiUrl', 'installedBase', 'fillBtn', 'replaceBtn', 'summary', 'retrieved', 'quoteCustomer', 'quoteReference', 'quoteProduct', 'quoteRegistration', 'quoteVehicle', 'quoteRetrieval', 'file', 'payload', 'saveSettings', 'loadBtn', 'pasteBtn', 'clearBtn', 'templateBtn', 'toggleCode'];
    const elements = Object.fromEntries(ids.map((id) => [id, element(id)]));
    const session = {};
    let requested = null;
    const context = createContext({
        globalThis: {},
        console,
        URL,
        fetch: async (url, options) => {
            requested = { url, options };
            return {
                ok: true,
                status: 200,
                headers: { get: () => 'application/json' },
                json: async () => ({
                    success: true,
                    quoteReference: 'QTE-DEMO-000001',
                    product: 'Private Car',
                    vehicle: { registration: 'EX1 AMP', make: 'Example', model: 'Hatch' },
                    proposer: { firstName: 'Nora', surname: 'Field' },
                }),
            };
        },
        navigator: { clipboard: { writeText: async () => {} } },
        chrome: {
            permissions: { request: async () => true },
            storage: {
                local: { get: async () => ({}), set: async () => {} },
                session: {
                    get: async () => session,
                    set: async (value) => Object.assign(session, value),
                    remove: async () => {},
                },
            },
        },
        document: { getElementById: (id) => elements[id] ?? null },
    });
    context.globalThis = context;
    context.globalThis.EOLAS_API_BASE = 'http://127.0.0.1:8100';
    runInContext(readFileSync(new URL('./popup.js', import.meta.url), 'utf8'), context);
    elements.ionadCode.value = 'a'.repeat(40);
    await elements.retrieveBtn.dispatch('click');

    assert.equal(requested.url, 'http://127.0.0.1:8100/api/integrations/ionad/redeem');
    assert.equal(JSON.parse(requested.options.body).code, 'a'.repeat(40));
    assert.equal(requested.options.credentials, 'omit');
    assert.equal(elements.quoteCustomer.textContent, 'Nora Field');
    assert.equal(elements.quoteReference.textContent, 'QTE-DEMO-000001');
    assert.equal(elements.quoteProduct.textContent, 'Private Car');
    assert.equal(elements.quoteRegistration.textContent, 'EX1 AMP');
    assert.equal(elements.quoteVehicle.textContent, 'Example Hatch');
    assert.equal(elements.ionadCode.value, '');
    assert.equal(elements.status.textContent.includes('a'.repeat(40)), false);
    assert.equal(elements.retrieved.hidden, false);
    assert.equal(elements.fillBtn.disabled, false);
});

test('an invalid code is rejected before a request', async () => {
    const ids = ['status', 'ionadCode', 'retrieveBtn', 'apiUrl', 'fillBtn', 'retrieved'];
    const elements = Object.fromEntries(ids.map((id) => [id, element(id)]));
    let called = false;
    const context = createContext({
        globalThis: {},
        console,
        URL,
        fetch: async () => {
            called = true;
        },
        navigator: { clipboard: { writeText: async () => {} } },
        chrome: { permissions: { request: async () => true }, storage: { local: { get: async () => ({}) }, session: { get: async () => ({}), set: async () => {} } } },
        document: { getElementById: (id) => elements[id] ?? null },
    });
    context.globalThis = context;
    runInContext(readFileSync(new URL('./popup.js', import.meta.url), 'utf8'), context);
    elements.ionadCode.value = 'short-code';
    await elements.retrieveBtn.dispatch('click');
    assert.equal(called, false);
    assert.match(elements.status.textContent, /not valid or has expired/);
});
