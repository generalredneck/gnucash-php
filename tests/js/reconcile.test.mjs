// Run with:  node --test tests/js
import test from 'node:test';
import assert from 'node:assert/strict';

// The script is a plain browser script that attaches itself to `window`; give it one.
globalThis.window = {};
await import('../../public/js/reconcile.js');
const { parseMinor, format } = globalThis.window.reconcileMath;
const { reconciler } = globalThis.window;

test('parseMinor reads amounts the way statements print them', () => {
    const cases = [
        ['1,234.50', 123450], ['$12', 1200], ['(5.00)', -500], ['-3.1', -310], ['12.00-', -1200], ['+7', 700], ['.5', 50],
        ['  1 300.00 ', 130000], ['−3.00', -300], ['0', 0], ['0.00', 0], ['300.000', 30000], ['$-5', -500],
    ];
    for (const [text, want] of cases) assert.equal(parseMinor(text, 2), want, text);
    for (const bad of ['', '-', 'abc', '1,23.4', '1.2.3', '12abc', '1e5', '300.001', '1234567890123', null, undefined]) {
        assert.equal(parseMinor(bad, 2), null, String(bad));
    }
    assert.equal(parseMinor('5', 0), 5);
    assert.equal(parseMinor('0.005', 3), 5);
});

test('format writes integers with grouping and the right sign', () => {
    assert.equal(format(123450, 2), '1,234.50');
    assert.equal(format(-7, 2), '-0.07');
    assert.equal(format(0, 2), '0.00');
    assert.equal(format(100000000, 2), '1,000,000.00');
    assert.equal(format(5, 0), '5');
});

const rows = [
    { g: 'a', d: '2026-01-01', n: '', desc: 'Opening', memo: '', a: 100000 },
    { g: 'b', d: '2026-01-05', n: '', desc: 'Deposit', memo: '', a: 30000 },
    { g: 'c', d: '2026-01-09', n: '', desc: 'Costco', memo: '', a: -7525 },
    { g: 'd', d: '2026-02-09', n: '', desc: 'Later', memo: '', a: -1000 },
];
const make = (over = {}) => reconciler({ rows, start: 0, scale: 2, credit: false, date: '2026-01-31', ending: '', checked: { a: true, b: true }, ...over });

test('the difference follows the ticks and the statement date', () => {
    const r = make({ ending: '1,300.00' });
    assert.equal(r.differenceMinor, 0);
    assert.equal(r.canFinish, true);
    r.checked.c = true;
    assert.equal(r.differenceMinor, 7525);                  // ending 1300.00 - reconciled 1224.75
    assert.equal(r.canFinish, false);
    r.ending = '1,224.75';
    assert.equal(r.differenceMinor, 0);
    // a later transaction is not shown, and ticking it counts for nothing until the date moves
    r.checked.d = true;
    assert.deepEqual(r.debits.map(x => x.g), ['a', 'b']);
    assert.deepEqual(r.credits.map(x => x.g), ['c']);
    assert.equal(r.differenceMinor, 0);
    assert.deepEqual(r.tickedList, ['a', 'b', 'c']);
    r.date = '2026-02-28';
    assert.deepEqual(r.tickedList, ['a', 'b', 'c', 'd']);
    assert.equal(r.differenceMinor, 1000);
});

test('no ending balance means no difference, and no finishing', () => {
    const r = make();
    assert.equal(r.endingMinor, null);
    assert.equal(r.differenceMinor, null);
    assert.equal(r.canFinish, false);
    r.ending = 'oops';
    assert.equal(r.canFinish, false);
});

test('nothing ticked cannot be finished even at zero', () => {
    const r = make({ checked: {}, ending: '0' });
    assert.equal(r.differenceMinor, 0);
    assert.equal(r.canFinish, false);
});

test('a credit-natured account is typed and shown with the opposite sign', () => {
    const card = [{ g: 'x', d: '2026-01-02', n: '', desc: 'Charge', memo: '', a: -4217 }, { g: 'y', d: '2026-01-03', n: '', desc: 'Payment', memo: '', a: 1000 }];
    const r = reconciler({ rows: card, start: 0, scale: 2, credit: true, date: '2026-01-31', ending: '32.17', checked: { x: true, y: true } });
    assert.equal(r.endingMinor, -3217);                     // owing 32.17 is -32.17 raw
    assert.equal(r.reconciledMinor, -3217);
    assert.equal(r.differenceMinor, 0);
    assert.equal(r.money(r.reconciledMinor), '32.17');      // shown as the balance owed
    assert.equal(r.canFinish, true);
});

test('tick all and untick all act on the list given, and the counts follow', () => {
    const r = make({ checked: {} });
    r.tickAll(r.debits, true);
    assert.equal(r.countOf(r.debits), 2);
    assert.equal(r.sumOf(r.debits), 130000);
    r.tickAll(r.debits, false);
    assert.equal(r.countOf(r.debits), 0);
});

test('the starting balance counts towards the reconciled balance', () => {
    const r = make({ start: 50000, checked: { b: true }, ending: '800.00' });
    assert.equal(r.reconciledMinor, 80000);
    assert.equal(r.differenceMinor, 0);
});

test('the page state has everything the buttons read (an undefined name throws in the browser)', () => {
    const r = make();
    for (const k of ['busy', 'canFinish', 'tickedList', 'differenceMinor', 'debits', 'credits']) assert.ok(k in r, k);
    assert.equal(r.busy, false);
});
