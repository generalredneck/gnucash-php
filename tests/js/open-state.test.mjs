// Run with:  node --test tests/js
import test from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = {};
await import('../../public/js/open-state.js');
const { clean, parse, serialize, resolve, store } = globalThis.window.openState;

const G1 = 'a'.repeat(32), G2 = 'b'.repeat(32);

test('a remembered choice wins over the default, in both directions', () => {
    const m = parse(JSON.stringify({ [G1]: 1, [G2]: 0 }));
    assert.equal(resolve(m, G1, false), true);
    assert.equal(resolve(m, G2, true), false);
    assert.equal(resolve(m, 'never-seen', true), true);
    assert.equal(resolve(m, 'never-seen', false), false);
});

test('junk in storage never breaks the page and is dropped', () => {
    for (const text of [null, undefined, '', 'not json', '[]', '"str"', '42', 'true', '{"a":', '[1,2,3]']) {
        assert.deepEqual(Object.keys(parse(text)), [], String(text));
    }
    const m = parse(JSON.stringify({ [G1]: 1, bad: 2, 'has space': 1, '': 1, [G2]: '1', ['x'.repeat(81)]: 1, 'ok-id_1': 0, nested: { a: 1 }, n: null }));
    assert.deepEqual(Object.keys(m).sort(), [G1, 'ok-id_1'].sort());
});

test('keys that could collide with object internals are harmless', () => {
    const m = parse('{"__proto__":1,"constructor":1,"toString":0,"hasOwnProperty":1}');
    assert.equal(Object.getPrototypeOf(m), null);
    assert.equal(({}).polluted, undefined);
    assert.equal(resolve(m, 'valueOf', true), true);          // not remembered, so the default
    assert.equal(resolve(parse('{}'), 'constructor', false), false);
    assert.equal(resolve(parse('{}'), '__proto__', false), false);
});

test('the map is capped, so storage cannot be used to make the page do unbounded work', () => {
    const big = {};
    for (let i = 0; i < 9000; i++) big['id' + i] = 1;
    assert.equal(Object.keys(parse(JSON.stringify(big))).length, 5000);
});

test('serialize round-trips and only ever writes clean entries', () => {
    const m = clean({ [G1]: 1, [G2]: 0, junk: 7 });
    assert.deepEqual(JSON.parse(serialize(m)), { [G1]: 1, [G2]: 0 });
    assert.equal(serialize(null), '{}');
});

// a stand-in for localStorage
const fakeStorage = (initial = {}) => {
    const data = { ...initial };
    return { getItem: k => (k in data ? data[k] : null), setItem: (k, v) => { data[k] = String(v); }, data };
};

test('store reads back what it wrote, under its own key', () => {
    globalThis.window.localStorage = fakeStorage({ other: 'untouched' });
    const s = store('k');
    assert.deepEqual(Object.keys(s.read()), []);
    s.write(clean({ [G1]: 1 }));
    assert.deepEqual(Object.fromEntries(Object.entries(store('k').read())), { [G1]: 1 });
    assert.equal(globalThis.window.localStorage.data.other, 'untouched');
});

test('two keys do not share state', () => {
    globalThis.window.localStorage = fakeStorage();
    store('sidebar').write(clean({ [G1]: 1 }));
    assert.deepEqual(Object.keys(store('statements').read()), []);
});

test('blocked storage means nothing is remembered and nothing throws', () => {
    globalThis.window.localStorage = { getItem() { throw new Error('SecurityError'); }, setItem() { throw new Error('SecurityError'); } };
    const s = store('k');
    assert.deepEqual(Object.keys(s.read()), []);
    assert.doesNotThrow(() => s.write(clean({ [G1]: 1 })));
});

test('a full or failing setItem does not throw', () => {
    globalThis.window.localStorage = { getItem: () => null, setItem() { throw new Error('QuotaExceededError'); } };
    assert.doesNotThrow(() => store('k').write(clean({ [G1]: 1 })));
});

test('no storage object at all is fine', () => {
    delete globalThis.window.localStorage;
    const s = store('k');
    assert.deepEqual(Object.keys(s.read()), []);
    assert.doesNotThrow(() => s.write(clean({ [G1]: 1 })));
});

test('storage that throws the moment it is touched (how browsers really block it) is survived', () => {
    Object.defineProperty(globalThis.window, 'localStorage', { configurable: true, get() { throw new DOMException('denied', 'SecurityError'); } });
    let s;
    assert.doesNotThrow(() => { s = store('k'); });
    assert.deepEqual(Object.keys(s.read()), []);
    assert.doesNotThrow(() => s.write(clean({ [G1]: 1 })));
    delete globalThis.window.localStorage;
});

test('store.write drops anything that is not a clean entry, whatever it was handed', () => {
    const ls = fakeStorage();
    globalThis.window.localStorage = ls;
    store('k').write({ [G1]: 1, junk: 7, 'bad key': 1, [G2]: 'yes' });
    assert.deepEqual(JSON.parse(ls.data.k), { [G1]: 1 });
});
