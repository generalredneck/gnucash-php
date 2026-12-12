<?php

use App\Gnucash\Reports\Csv;
use App\Gnucash\Support\Amount;

it('neutralises text that a spreadsheet would run as a formula', function (string $evil) {
    expect(Csv::cell($evil))->toBe("'".$evil);
})->with(['=1+1', '+SUM(A1)', '-2+3', '@cmd', "=HYPERLINK(\"http://x\")", "\tcmd", "\rcmd"]);

it('leaves ordinary text alone', function () {
    expect(Csv::cell('Expenses:Food'))->toBe('Expenses:Food')->and(Csv::cell('  indented'))->toBe('  indented')->and(Csv::cell(''))->toBe('');
});

it('writes amounts as exact plain decimals, including negatives, never as formulas', function () {
    expect(Csv::cell(Amount::fromDecimal('-1234.5')))->toBe('-1234.50')->and(Csv::cell(Amount::fromDecimal('0.1')->add(Amount::fromDecimal('0.2'))))->toBe('0.30')->and(Csv::cell(null))->toBe('')->and(Csv::cell(7))->toBe('7');
});

it('quotes commas, quotes and newlines', function () {
    $csv = Csv::render([['a,b', 'say "hi"', "line1\nline2", Amount::fromDecimal('1')]]);
    expect(str_getcsv(trim($csv), ',', '"', ''))->toBe(['a,b', 'say "hi"', "line1\nline2", '1.00']);
});
