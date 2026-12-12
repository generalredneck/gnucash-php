<?php

beforeEach(fn () => useBook(fixturePath()));

it('shows the overview with totals and flags the imbalance account', function () {
    receiptsDir(['receipt-1.jpg' => 'x']);
    $this->get('/')->assertOk()
        ->assertSee('Net worth')
        ->assertSee('Imbalance-USD')
        ->assertSee('-19.99')
        ->assertSee('1 of 1 attached files were found');
});

it('overview net worth equals assets plus liabilities from the oracle', function () {
    $g = collect(golden()['accounts'])->keyBy('fullname');
    // Raw (debit-positive) top-level totals; liabilities are negative in raw terms.
    $net = amt($g['Assets']['balance_raw_recursive'])->add(amt($g['Liabilities']['balance_raw_recursive']));
    $this->get('/')->assertOk()->assertSee(\App\Gnucash\Support\Money::format($net));
});

it('shows the lock banner when GnuCash holds the book', function () {
    $path = tempCopy(fixturePath());
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec("insert into gnclock values ('otherhost', 859)");
    $pdo = null;
    useBook($path);

    $this->get('/')->assertSee('GnuCash has this book locked')->assertSee('otherhost pid 859');
});

it('hides the lock banner when there is no lock', function () {
    $this->get('/')->assertDontSee('has this book locked');
});

it('serves a referenced receipt inline with hardening headers', function () {
    receiptsDir(['receipt-1.jpg' => "\xFF\xD8\xFF\xE0jpegbody"]);
    $res = $this->get(route('receipts.show', ['f' => 'receipt-1.jpg']));
    $res->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($res->headers->get('Content-Security-Policy'))->toContain('sandbox');
    expect($res->headers->get('Content-Disposition'))->toStartWith('inline');
});

it('forces a download for files that are not images or PDFs', function () {
    $dir = receiptsDir(['evil.html' => '<script>alert(1)</script>']);
    $path = tempCopy(fixturePath());
    $pdo = new PDO('sqlite:'.$path);
    $tx = $pdo->query('select guid from transactions limit 1')->fetchColumn();
    $pdo->exec("insert into slots (obj_guid,name,slot_type,string_val) values ('$tx','assoc_uri',4,'evil.html')");
    $pdo = null;
    useBook($path);

    $res = $this->get(route('receipts.show', ['f' => 'evil.html']));
    $res->assertOk();
    expect($res->headers->get('Content-Disposition'))->toStartWith('attachment');
    expect($res->headers->get('Content-Type'))->toBe('application/octet-stream');
});

it('404s for unreferenced files, traversal and missing params', function (string $q) {
    receiptsDir(['secret.txt' => 'x', 'receipt-1.jpg' => 'x']);
    $this->get('/receipts'.$q)->assertNotFound();
})->with(['', '?f=', '?f=secret.txt', '?f=..%2F..%2F.env', '?f=%2Fetc%2Fpasswd', '?f=nope.jpg']);
