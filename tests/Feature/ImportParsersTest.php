<?php

use App\Gnucash\Import\AmountParser;
use App\Gnucash\Import\CsvReader;
use App\Gnucash\Import\DateParser;
use App\Gnucash\Import\MappingGuesser;
use App\Gnucash\Import\Text;
use App\Gnucash\Write\WriteRejected;

function csvCells(string $bytes, ?string $delim = null): array
{
    return array_map(fn ($r) => $r['cells'], CsvReader::read($bytes, $delim)['records']);
}

// --- CsvReader ---------------------------------------------------------------------------------------------------

it('reads quoted values, doubled quotes, embedded newlines and every line-ending style', function () {
    $bytes = "Date,Description,Amount\r\n2026-01-05,\"Smith, \"\"Bob\"\" & Co\",-4.50\r\n2026-01-06,\"two\nlines\",10\r2026-01-07,plain,1\n";
    $r = CsvReader::read($bytes);
    expect($r['delimiter'])->toBe(',')
        ->and(array_column($r['records'], 'cells'))->toBe([
            ['Date', 'Description', 'Amount'],
            ['2026-01-05', 'Smith, "Bob" & Co', '-4.50'],
            ['2026-01-06', "two\nlines", '10'],
            ['2026-01-07', 'plain', '1'],
        ])
        // the record that spans two physical lines moves the next record's line number down by one
        ->and(array_column($r['records'], 'line'))->toBe([1, 2, 3, 5]);
});

it('keeps blank lines as empty records, with the real line numbers, so "lines to skip" counts them as GnuCash does', function () {
    $r = CsvReader::read("a,b\n\n   \n,\nc,d\n");
    expect(array_column($r['records'], 'cells'))->toBe([['a', 'b'], [''], [''], ['', ''], ['c', 'd']])
        ->and(array_column($r['records'], 'line'))->toBe([1, 2, 3, 4, 5])
        ->and(CsvReader::nonBlank($r['records']))->toHaveCount(2);
    // a trailing newline is not an extra empty record
    expect(CsvReader::read("a,b\n")['records'])->toHaveCount(1)->and(CsvReader::read("a,b")['records'])->toHaveCount(1);
});

it('reads a UTF-8 byte-order mark, UTF-16 and Windows-1252', function () {
    expect(csvCells("\xEF\xBB\xBFa,b\n1,2"))->toBe([['a', 'b'], ['1', '2']])
        ->and(csvCells(mb_convert_encoding("\u{FEFF}a,caf\u{E9}\n1,2", 'UTF-16LE', 'UTF-8')))->toBe([['a', "caf\u{E9}"], ['1', '2']])
        ->and(csvCells("a,caf\xE9\n1,2"))->toBe([['a', "caf\u{E9}"], ['1', '2']])
        ->and(CsvReader::read("a,caf\xE9\n")['encoding'])->toBe('Windows-1252');
});

it('rejects binary data, an unterminated quote and absurdly wide lines with a message', function (string $bytes, string $needle) {
    expect(fn () => CsvReader::read($bytes))->toThrow(WriteRejected::class, $needle);
})->with([
    'binary' => ["PK\x03\x04\0\0\0abc", 'binary data'],
    'unterminated quote' => ["a,b\n1,\"oops\n2,3\n", 'quote opened on line 2'],
    'too wide' => [implode(',', range(1, 300)), 'columns'],
]);

it('detects the separator and treats a preset separator only as a hint', function () {
    expect(CsvReader::read("a;b;c\n1;2;3")['delimiter'])->toBe(';')
        ->and(CsvReader::read("a\tb\n1\t2")['delimiter'])->toBe("\t")
        ->and(CsvReader::read("a|b|c\n1|2|3")['delimiter'])->toBe('|')
        ->and(CsvReader::read("a,b,c\n1,2,3", "\t")['delimiter'])->toBe(',');     // preset says tab, file has none
});

it('does not split on a comma inside a quoted value when detecting', function () {
    expect(CsvReader::read("\"a,b\";c\n\"1,2\";3")['delimiter'])->toBe(';');
});

// --- DateParser --------------------------------------------------------------------------------------------------

it('reads the date formats banks use', function (string $raw, string $format, ?string $expected) {
    expect(DateParser::parse($raw, $format))->toBe($expected);
})->with([
    ['2026-01-31', 'ymd', '2026-01-31'],
    ['2026/1/5', 'ymd', '2026-01-05'],
    ['20260105', 'ymd', '2026-01-05'],
    ['01/31/2026', 'mdy', '2026-01-31'],
    ['1/5/26', 'mdy', '2026-01-05'],
    ['31/01/2026', 'dmy', '2026-01-31'],
    ['31.01.2026', 'dmy', '2026-01-31'],
    ['Jan 5, 2026', 'mdy', '2026-01-05'],
    ['2026-01-05 13:45:10', 'ymd', '2026-01-05'],
    ['2026-01-05T13:45:10Z', 'ymd', '2026-01-05'],
    ['1/5/2026 1:45 PM', 'mdy', '2026-01-05'],
    ['2026-02-30', 'ymd', null],            // not a day
    ['13/13/2026', 'mdy', null],            // not a month
    ['31/01/2026', 'mdy', null],            // right date, wrong format
    ['1/5/1969', 'mdy', null],              // outside the years GnuCash accepts
    ['', 'ymd', null],
    ['soon', 'ymd', null],
]);

it('says whether the file alone settles day-first versus month-first', function () {
    expect(DateParser::candidates(['01/15/2026', '02/03/2026']))->toBe(['mdy'])
        ->and(DateParser::candidates(['15/01/2026', '02/03/2026']))->toBe(['dmy'])
        ->and(DateParser::candidates(['01/02/2026']))->toBe(['mdy', 'dmy'])
        ->and(DateParser::candidates(['2026-01-02', '2026-03-04']))->toBe(['ymd'])
        ->and(DateParser::candidates(['hello']))->toBe([]);
});

// --- AmountParser ------------------------------------------------------------------------------------------------

it('reads amounts the way exports write them', function (string $raw, string $decimal, ?string $expected, bool $error = false) {
    [$norm, $err] = AmountParser::parse($raw, $decimal);
    expect($norm)->toBe($expected)->and($err !== null)->toBe($error);
})->with([
    ['1,234.50', '.', '1234.50'],
    ['(12.00)', '.', '-12.00'],
    ['-$5', '.', '-5'],
    ['$-5.25', '.', '-5.25'],
    ['12.00-', '.', '-12.00'],
    ['+7', '.', '7'],
    ['$1,000', '.', '1000'],
    ['USD 3.10', '.', '3.10'],
    ['1.234,50', ',', '1234.50'],
    ['€5,00', ',', '5.00'],
    ["1\u{00A0}234,50", ',', '1234.50'],
    ['−3.00', '.', '-3.00'],
    ['0.00', '.', '0.00'],
    ['-0.00', '.', '0.00'],
    ['.5', '.', '0.5'],
    ['', '.', null],
    ['-', '.', null],
    ['abc', '.', null, true],
    ['1,23.4', '.', null, true],        // a comma that groups the wrong way
    ['1.2.3', '.', null, true],
    ['12abc', '.', null, true],
    ['1e5', '.', null, true],
    ['1234567890123', '.', null, true], // more than 12 digits
]);

it('converts to exact minor units and refuses to round', function () {
    expect(AmountParser::toMinor('1234.5', 2))->toBe([123450, null])
        ->and(AmountParser::toMinor('-0.07', 2))->toBe([-7, null])
        ->and(AmountParser::toMinor('12.500', 2))->toBe([1250, null])     // trailing zeros are fine
        ->and(AmountParser::toMinor('5', 2))->toBe([500, null])
        ->and(AmountParser::toMinor('0.005', 3))->toBe([5, null])
        ->and(AmountParser::toMinor('-12.005', 2)[0])->toBeNull()
        ->and(AmountParser::toMinor('-12.005', 2)[1])->toContain('more than 2 decimal');
});

// --- Text and the guesser ----------------------------------------------------------------------------------------

it('splits descriptions into comparable words', function () {
    expect(Text::words("  ID:42; Hello,  WORLD! (x) "))->toBe(['id:42', 'hello', 'world', 'x'])
        ->and(Text::normalize('ACH  Deposit -- Stripe'))->toBe('ach deposit stripe')
        ->and(Text::similarity('AMAZON MKTPLACE 123', 'amazon mktplace 123'))->toBe(1.0)
        ->and(Text::similarity('STRIPE PAYOUT', 'Stripe'))->toBeGreaterThanOrEqual(0.8)
        ->and(Text::similarity('Costco', 'Shell Oil'))->toBe(0.0)
        ->and(Text::similarity('', 'x'))->toBe(0.0);
});

it('guesses a mapping from header words', function () {
    $m = MappingGuesser::guess(CsvReader::read("Posted,Payee,Amount,Balance\n2026-01-05,Coffee,-4.50,100.00\n")['records']);
    expect($m->skipTop)->toBe(1)->and($m->roles)->toBe(['date', 'description', 'amount', 'balance'])
        ->and($m->problems())->toBe([]);
});

it('guesses deposit and withdrawal columns, and a decimal comma', function () {
    $m = MappingGuesser::guess(CsvReader::read("Date;Description;Debit;Credit\n05.01.2026;Kaffee;4,50;\n06.01.2026;Gehalt;;1.200,00\n")['records']);
    expect($m->roles)->toBe(['date', 'description', 'withdrawal', 'deposit'])->and($m->decimal)->toBe(',');
});

it('guesses a mapping for a file with no header from what the cells look like', function () {
    $m = MappingGuesser::guess(CsvReader::read("01/05/2026,Coffee Shop Downtown,-4.50\n01/06/2026,Payroll Deposit January,1200.00\n")['records']);
    expect($m->skipTop)->toBe(0)->and($m->roles)->toBe(['date', 'description', 'amount']);
});

it('finds the header and the first data line under a bank-style preamble', function () {
    $csv = "Description\t\tSummary Amt.\nBeginning balance as of 11/01/2026\t\t1,234.56\nTotal credits\t\t500.00\nTotal debits\t\t-300.00\nEnding balance as of 11/30/2026\t\t1,434.56\n\nDate\tDescription\tAmount\tRunning Bal.\n11/02/2026\tSOME VENDOR\t-25.00\t1,209.56\n";
    $m = MappingGuesser::guess(CsvReader::read($csv)['records'], "\t");
    expect($m->skipTop)->toBe(7)->and($m->roles)->toBe(['date', 'description', 'amount', 'balance']);
});
