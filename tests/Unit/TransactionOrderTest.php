<?php

use App\Gnucash\Support\TransactionOrder;

function orow(string $date, string $num = '', string $enter = '2026-01-01 00:00:00', string $desc = '', string $guid = 'a'): array
{
    return ['date' => $date, 'num' => $num, 'enter' => $enter, 'description' => $desc, 'guid' => $guid];
}

function sortedGuids(array $rows): array
{
    usort($rows, TransactionOrder::compare(...));

    return array_column($rows, 'guid');
}

it('orders by posted date first', function () {
    expect(sortedGuids([orow('2026-02-01', guid: 'b'), orow('2026-01-01', guid: 'a')]))->toBe(['a', 'b']);
});

it('compares numeric transaction numbers as numbers, not strings', function () {
    expect(sortedGuids([orow('2026-01-01', '10', guid: 'ten'), orow('2026-01-01', '9', guid: 'nine'), orow('2026-01-01', '100', guid: 'hundred')]))
        ->toBe(['nine', 'ten', 'hundred']);
});

it('puts an empty number before a numbered transaction on the same day', function () {
    expect(sortedGuids([orow('2026-01-01', '101', guid: 'n'), orow('2026-01-01', '', guid: 'e')]))->toBe(['e', 'n']);
});

it('falls back to string comparison for non-numeric numbers', function () {
    expect(sortedGuids([orow('2026-01-01', 'B2', guid: 'b'), orow('2026-01-01', 'A9', guid: 'a')]))->toBe(['a', 'b']);
});

it('breaks ties by entry time, then description, then guid', function () {
    expect(sortedGuids([
        orow('2026-01-01', enter: '2026-01-02 00:00:00', guid: 'late'),
        orow('2026-01-01', enter: '2026-01-01 00:00:00', guid: 'early'),
    ]))->toBe(['early', 'late']);
    expect(sortedGuids([orow('2026-01-01', desc: 'b', guid: 'x'), orow('2026-01-01', desc: 'a', guid: 'y')]))->toBe(['y', 'x']);
    expect(sortedGuids([orow('2026-01-01', guid: 'z'), orow('2026-01-01', guid: 'y')]))->toBe(['y', 'z']);
});
