<?php

use App\Gnucash\Import\ImportMapping;
use App\Gnucash\Import\ImportPlanner;
use App\Gnucash\Services\AccountTree;
use App\Gnucash\Write\BookLocked;
use App\Gnucash\Write\ConflictDetected;
use App\Gnucash\Write\TransactionWriter;
use App\Gnucash\Write\WriteRejected;

it('reads every line and says what each one is', function () {
    writableBook();
    $plan = impPlan(IMP_CSV);
    $rows = $plan['rows'];

    expect($plan['counts'])->toBe(['new' => 3, 'imported' => 0, 'match' => 2, 'maybe' => 1, 'skipped' => 2, 'error' => 1])
        ->and($plan['delimiter'])->toBe(',')->and($plan['scale'])->toBe(2);

    $by = impByPayee($plan);
    // same amount, near date, similar words -> the transaction is already in the book
    expect($by['DEPOSIT CASH']['status'])->toBe('match')->and($by['DEPOSIT CASH']['action'])->toBe('skip')      // and it is cleared already
        ->and($by['PAY CARD ONLINE']['status'])->toBe('match')->and($by['PAY CARD ONLINE']['action'])->toBe('clear')
        ->and($by['PAY CARD ONLINE']['match']['description'])->toBe('Pay card')
        // same amount and a nearby date, but a different description: add it, but flag it
        ->and($by['Something else']['status'])->toBe('maybe')->and($by['Something else']['action'])->toBe('add')
        // same amount as the Costco split but eleven days later: new
        ->and($by['COSTCO WHOLESALE']['status'])->toBe('new')
        ->and($by['COSTCO WHOLESALE']['amount'])->toBe(-7525)
        ->and($by['Weird']['status'])->toBe('error')->and($by['Weird']['errors'][0])->toContain('"abc" is not an amount')
        ->and($by['No amount here']['status'])->toBe('skipped')->and($by['No amount here']['reason'])->toContain('No amount')
        ->and($by['Total']['status'])->toBe('skipped');

    // two identical lines in one file are two transactions, with different ids
    $vendors = array_values(array_filter($rows, fn ($r) => $r['payee'] === 'New Vendor'));
    expect($vendors)->toHaveCount(2)->and($vendors[0]['id'])->not->toBe($vendors[1]['id'])
        ->and($vendors[0]['id'])->toMatch('/^csv1:[0-9a-f]{40}$/');
});

it('gives the same ids every time for the same file, so re-importing is recognised', function () {
    writableBook();
    $a = collect(impPlan(IMP_CSV)['rows'])->pluck('id', 'line')->all();
    $b = collect(impPlan(IMP_CSV)['rows'])->pluck('id', 'line')->all();
    expect($a)->toBe($b);
    // ...but the same line for another account is a different line
    $other = collect(impPlan(IMP_CSV, null, 'Assets:Current Assets:Cash')['rows'])->pluck('id', 'line')->all();
    expect($other)->not->toBe($a);
});

it('uses the transaction id column to recognise a line when the file has one', function () {
    writableBook();
    $csv = "Date,Description,Amount,Id\n2026-02-01,Thing,-5.00,TX-1\n2026-02-09,Thing (renamed),-5.00,TX-1\n";
    $m = impMapping(['roles' => ['date', 'description', 'amount', 'id']]);
    $rows = impPlan($csv, $m)['rows'];
    // same id and same everything but the date/description: the second is a second occurrence, not the same line
    expect($rows[0]['id'])->not->toBe($rows[1]['id']);
});

it('reads deposit and withdrawal columns, a decimal comma and day-first dates', function () {
    writableBook();
    $csv = "Datum;Text;Soll;Haben\n05.02.2026;Miete;1.200,00;\n25.02.2026;Gehalt;;2.500,50\n";
    $m = impMapping(['delimiter' => ';', 'decimal' => ',', 'dateFormat' => 'auto', 'roles' => ['date', 'description', 'withdrawal', 'deposit']]);
    $by = impByPayee(impPlan($csv, $m));      // 25.02 can only be day-first, which settles 05.02 too
    expect($by['Miete']['amount'])->toBe(-120000)->and($by['Gehalt']['amount'])->toBe(250050)
        ->and($by['Miete']['date'])->toBe('2026-02-05')->and($by['Gehalt']['date'])->toBe('2026-02-25');
});

it('adds several amount columns, subtracting negated ones, like GnuCash does', function () {
    writableBook();
    $csv = "Date,Description,Gross,Fee\n2026-02-01,Sale,100.00,3.20\n";
    $m = impMapping(['roles' => ['date', 'description', 'amount', 'amount_neg']]);
    expect(impByPayee(impPlan($csv, $m))['Sale']['amount'])->toBe(9680);
});

it('flags a date format it had to guess', function () {
    writableBook();
    $plan = impPlan("Date,Description,Amount\n01/02/2026,Thing,5.00\n", impMapping(['dateFormat' => 'auto']));
    expect($plan['notes'][0])->toContain('more than one way');
});

it('refuses a file with too many lines, a mapping without a date, and a placeholder account', function () {
    writableBook();
    config(['gnucash.import_max_rows' => 3]);
    expect(fn () => impPlan("h\n".implode("\n", array_map(fn ($i) => "2026-01-0$i,x$i,1.00", range(1, 5)))))->toThrow(WriteRejected::class, 'limit is 3');
    config(['gnucash.import_max_rows' => 2000]);
    expect(fn () => impPlan("a,b\n1,2", impMapping(['roles' => ['description', 'description']])))->toThrow(WriteRejected::class, 'date')
        ->and(fn () => impPlan("Date,D,A\n2026-01-01,x,1", null, 'Assets'))->toThrow(WriteRejected::class, 'placeholder');
});

it('uses a category column when the file names an existing account, and warns about one it does not know', function () {
    writableBook();
    $csv = "Date,Description,Amount,Account\n2026-02-01,A,-5.00,Expenses:Food\n2026-02-02,B,-6.00,Food\n2026-02-03,C,-7.00,Nowhere\n";
    $by = impByPayee(impPlan($csv, impMapping(['roles' => ['date', 'description', 'amount', 'category']])));
    expect($by['A']['category'])->toBe('Expenses:Food')->and($by['B']['category'])->toBe('Expenses:Food')
        ->and($by['C']['category'])->toBe('')->and($by['C']['warnings'][0])->toContain('"Nowhere"');
});

// --- suggestions -------------------------------------------------------------------------------------------------

it('suggests the category the same description was filed under before', function () {
    writableBook();
    $by = impByPayee(impPlan("Date,Description,Amount\n2026-03-01,Deposit cash,50.00\n2026-03-02,PAY CARD ONLINE,-42.00\n2026-03-03,Mystery deposit,5.00\n"));
    expect($by['Deposit cash']['category'])->toBe('Assets:Current Assets:Cash')->and($by['Deposit cash']['suggestion']['basis'])->toContain('same description')
        ->and($by['PAY CARD ONLINE']['category'])->toBe('Liabilities:Credit Card')
        // "Mystery deposit" was filed under Imbalance-USD: never suggested
        ->and($by['Mystery deposit']['category'])->not->toContain('Imbalance');
});

it('uses what GnuCash itself learned (import-map-bayes) for the account', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    sqlite($path)->prepare("insert into slots (obj_guid, name, slot_type, int64_val, string_val, double_val, timespec_val, guid_val, numeric_val_num, numeric_val_denom, gdate_val) values (?, ?, 1, 6, NULL, 0, '1970-01-01 00:00:00', NULL, 0, 1, NULL)")
        ->execute([accountGuid(IMP_CHECKING), 'import-map-bayes/WHOLESALE/'.$food]);
    $by = impByPayee(impPlan("Date,Description,Amount\n2026-03-01,COSTCO WHOLESALE #4,-20.00\n"));
    expect($by['COSTCO WHOLESALE #4']['category'])->toBe('Expenses:Food');
});

// --- writing -----------------------------------------------------------------------------------------------------

/** Plan rows ready for importRows(), with categories chosen for the new ones. */
function impSend(array $plan, array $categories = []): array
{
    return collect($plan['rows'])->filter(fn ($r) => $r['action'] !== 'skip')->map(function ($r) use ($categories) {
        $r['category'] = $categories[$r['payee']] ?? ($r['category'] ?: 'Expenses:Food');
        $r['split'] = $r['action'] === 'clear' ? $r['match']['split'] : null;

        return $r;
    })->values()->all();
}

it('writes the new lines as ordinary two-split transactions and clears the matched one', function () {
    $path = writableBook();
    $before = balancesNow();
    $txBefore = (int) sqlite($path)->query('select count(*) from transactions')->fetchColumn();
    $plan = impPlan(IMP_CSV);
    $send = impSend($plan, ['COSTCO WHOLESALE' => 'Expenses:Supplies', 'New Vendor' => 'Expenses:Food']);
    // the file: 3 new + 1 maybe (add) -> 4 adds; 1 clear
    expect(collect($send)->countBy('action')->all())->toBe(['clear' => 1, 'add' => 4]);

    $r = app(TransactionWriter::class)->importRows(accountGuid(IMP_CHECKING), $send);
    expect($r)->toBe(['added' => 4, 'cleared' => 1, 'skipped' => 0]);

    $pdo = sqlite($path);
    expect((int) $pdo->query('select count(*) from transactions')->fetchColumn())->toBe($txBefore + 4);
    $now = balancesNow();
    // Checking: -75.25 -10 -10 +19.99 ; Food: +10 +10 -19.99 ... Supplies +75.25
    expect($now['Assets:Current Assets:Checking'])->toBe(number_format((float) $before['Assets:Current Assets:Checking'] - 75.25 - 20 + 19.99, 2, '.', ''))
        ->and($now['Expenses:Supplies'])->toBe(number_format((float) $before['Expenses:Supplies'] + 75.25, 2, '.', ''));

    // the lines carry GnuCash's own bookkeeping
    $vendor = $pdo->query("select t.guid, t.post_date, t.num, t.currency_guid from transactions t where t.description = 'New Vendor' order by t.guid limit 1")->fetch(PDO::FETCH_ASSOC);
    expect($vendor['post_date'])->toBe('2026-01-21 10:59:00');
    $slots = $pdo->query("select name, slot_type, string_val, gdate_val from slots where obj_guid = '{$vendor['guid']}'")->fetchAll(PDO::FETCH_ASSOC);
    expect($slots)->toHaveCount(1)->and($slots[0]['name'])->toBe('date-posted')->and($slots[0]['gdate_val'])->toBe('20260121');
    $online = $pdo->query("select s.account_guid, o.string_val, o.slot_type from slots o join splits s on s.guid = o.obj_guid where o.name = 'online_id' and s.tx_guid = '{$vendor['guid']}'")->fetchAll(PDO::FETCH_ASSOC);
    expect($online)->toHaveCount(1)->and($online[0]['account_guid'])->toBe(accountGuid(IMP_CHECKING))->and($online[0]['slot_type'])->toBe(4)
        ->and($online[0]['string_val'])->toMatch('/^csv1:[0-9a-f]{40}$/');

    // the matched transaction is now cleared, and tagged, and was not duplicated
    $paid = $pdo->query("select s.reconcile_state, s.reconcile_date from splits s join transactions t on t.guid = s.tx_guid where t.description = 'Pay card' and s.account_guid = '".accountGuid(IMP_CHECKING)."'")->fetch(PDO::FETCH_ASSOC);
    expect($paid['reconcile_state'])->toBe('c')->and($paid['reconcile_date'])->not->toBe('1970-01-01 00:00:00')
        ->and((int) $pdo->query("select count(*) from transactions where description = 'PAY CARD ONLINE'")->fetchColumn())->toBe(0);
    expect($pdo->query('pragma integrity_check')->fetchColumn())->toBe('ok')
        ->and((int) $pdo->query('select count(*) from gnclock')->fetchColumn())->toBe(0);
    // every transaction in the book still balances
    expect((int) $pdo->query('select count(*) from (select tx_guid from splits group by tx_guid having sum(value_num) != 0)')->fetchColumn())->toBe(0);
    expect(glob(config('gnucash.backup_dir').'/*'))->not->toBe([]);                           // backed up first
});

it('recognises lines it imported before and never imports them twice', function () {
    writableBook();
    $send = impSend(impPlan(IMP_CSV));
    $w = app(TransactionWriter::class);
    $guid = accountGuid(IMP_CHECKING);
    expect($w->importRows($guid, $send)['added'])->toBe(4);

    // a double submit (same rows again): nothing more is written
    expect($w->importRows($guid, $send))->toBe(['added' => 0, 'cleared' => 0, 'skipped' => 5]);

    // planning the same file again shows them as imported
    $again = impPlan(IMP_CSV);
    expect(collect($again['rows'])->where('status', 'imported')->count())->toBe(5)    // 4 adds + the cleared one, all tagged
        ->and($again['counts']['new'])->toBe(0);
    expect(collect($again['rows'])->where('status', 'imported')->every(fn ($r) => $r['action'] === 'skip'))->toBeTrue();
});

it('writes all of it or none of it', function () {
    $path = writableBook();
    $digest = bookDigest($path);
    $send = impSend(impPlan(IMP_CSV));
    $send[2]['category'] = 'Expenses:Nope';                                              // one bad line among good ones
    try {
        app(TransactionWriter::class)->importRows(accountGuid(IMP_CHECKING), $send);
        $this->fail('expected a rejection');
    } catch (WriteRejected $e) {
        expect(array_keys($e->errors))->toBe(["rows.{$send[2]['i']}"])->and($e->errors["rows.{$send[2]['i']}"])->toContain('No account');
    }
    expect(bookDigest($path))->toBe($digest);
});

it('refuses rows it should not trust', function (callable $tamper, string $needle) {
    $path = writableBook();
    $digest = bookDigest($path);
    $send = impSend(impPlan(IMP_CSV));
    $send = $tamper($send);
    expect(fn () => app(TransactionWriter::class)->importRows(accountGuid(IMP_CHECKING), $send))->toThrow(WriteRejected::class, $needle);
    expect(bookDigest($path))->toBe($digest);
})->with([
    'a made-up id' => [fn ($r) => array_replace($r, [0 => [...$r[0], 'id' => 'whatever']]), 'cannot be imported'],
    'the same id twice' => [fn ($r) => [...$r, [...$r[1], 'i' => 99]], 'cannot be imported'],
    'an unknown action' => [fn ($r) => array_replace($r, [0 => [...$r[0], 'action' => 'delete']]), 'cannot be imported'],
    'a zero amount' => [fn ($r) => array_replace($r, [0 => [...$r[0], 'amount' => 0]]), 'zero'],
    'clear with no transaction' => [fn ($r) => array_replace($r, [0 => [...$r[0], 'action' => 'clear', 'split' => null]]), 'no transaction to clear'],
    'a category that is a placeholder' => [fn ($r) => array_replace($r, [3 => [...$r[3], 'category' => 'Expenses']]), 'placeholder'],
    'a bad date' => [fn ($r) => array_replace($r, [3 => [...$r[3], 'date' => '2026-02-30']]), 'valid date'],
]);

it('stops if a transaction it was going to clear has changed since the preview', function () {
    $path = writableBook();
    $send = impSend(impPlan(IMP_CSV));
    $clear = collect($send)->firstWhere('action', 'clear');
    // someone edits the matched transaction between the preview and the import
    sqlite($path)->exec("update splits set value_num = -9999, quantity_num = -9999 where guid = '{$clear['match']['split']}'");
    $digest = bookDigest($path);
    expect(fn () => app(TransactionWriter::class)->importRows(accountGuid(IMP_CHECKING), $send))->toThrow(ConflictDetected::class, 'was changed');
    expect(bookDigest($path))->toBe($digest);
});

it('leaves a split that is already cleared or reconciled as it is, but still tags it', function () {
    $path = writableBook();
    $csv = "Date,Description,Amount\n2026-01-05,DEPOSIT CASH,300.00\n";
    $plan = impPlan($csv);
    $row = $plan['rows'][0];
    expect($row['action'])->toBe('skip');
    $row['action'] = 'clear';
    $row['split'] = $row['match']['split'];
    $before = sqlite($path)->query("select reconcile_state, reconcile_date from splits where guid = '{$row['split']}'")->fetch(PDO::FETCH_ASSOC);
    expect($before['reconcile_state'])->toBe('c');
    $r = app(TransactionWriter::class)->importRows(accountGuid(IMP_CHECKING), [$row]);
    $after = sqlite($path)->query("select reconcile_state, reconcile_date from splits where guid = '{$row['split']}'")->fetch(PDO::FETCH_ASSOC);
    expect($r['cleared'])->toBe(0)->and($after)->toBe($before);
});

it('does nothing, and writes nothing, when every row is skipped', function () {
    $path = writableBook();
    $digest = bookDigest($path);
    expect(app(TransactionWriter::class)->importRows(accountGuid(IMP_CHECKING), []))->toBe(['added' => 0, 'cleared' => 0, 'skipped' => 0])
        ->and(bookDigest($path))->toBe($digest);
});

it('refuses to import into a book that is read-only or locked', function () {
    $path = writableBook();
    $send = impSend(impPlan(IMP_CSV));
    config(['gnucash.writable' => false]);
    expect(fn () => app(TransactionWriter::class)->importRows(accountGuid(IMP_CHECKING), $send))->toThrow(WriteRejected::class, 'turned off');
    config(['gnucash.writable' => true]);
    sqlite($path)->exec("insert into gnclock (Hostname, PID) values ('otherhost', 4242)");
    $digest = bookDigest($path);
    expect(fn () => app(TransactionWriter::class)->importRows(accountGuid(IMP_CHECKING), $send))->toThrow(BookLocked::class)
        ->and(bookDigest($path))->toBe($digest);
});

it('refuses an import with more rows than the limit', function () {
    writableBook();
    config(['gnucash.import_max_rows' => 2]);
    expect(fn () => app(TransactionWriter::class)->importRows(accountGuid(IMP_CHECKING), array_fill(0, 3, ['i' => 1, 'action' => 'skip'])))->toThrow(WriteRejected::class, 'Too many');
});

it('counts blank lines in "lines to skip", as GnuCash does, so a saved setting lines up', function () {
    writableBook();
    $csv = "Description\t\tSummary Amt.\nBeginning balance\t\t1.00\nTotal credits\t\t5.00\nTotal debits\t\t-3.00\nEnding balance\t\t3.00\n\nDate\tDescription\tAmount\n01/02/2026\tFIRST ROW\t-25.00\n01/03/2026\tSECOND ROW\t10.00\n";
    $plan = impPlan($csv, impMapping(['delimiter' => "\t", 'skipTop' => 7, 'dateFormat' => 'mdy']));
    expect(collect($plan['rows'])->pluck('payee')->all())->toBe(['FIRST ROW', 'SECOND ROW']);       // the first row is not lost
});

it('never changes a reconciled split, only tags it', function () {
    $path = writableBook();
    $row = impPlan("Date,Description,Amount\n2026-01-09,PAY CARD ONLINE,-42.17\n")['rows'][0];
    expect($row['action'])->toBe('clear');
    sqlite($path)->exec("update splits set reconcile_state = 'y', reconcile_date = '2026-01-31 00:00:00' where guid = '{$row['match']['split']}'");
    $row['split'] = $row['match']['split'];
    $r = app(TransactionWriter::class)->importRows(accountGuid(IMP_CHECKING), [$row]);
    $after = sqlite($path)->query("select reconcile_state, reconcile_date from splits where guid = '{$row['split']}'")->fetch(PDO::FETCH_ASSOC);
    expect($r['cleared'])->toBe(0)->and($after)->toBe(['reconcile_state' => 'y', 'reconcile_date' => '2026-01-31 00:00:00']);
});

it('only ever opens an upload through a 32-digit hex token', function () {
    $dir = sys_get_temp_dir().'/impf_'.bin2hex(random_bytes(4));
    config(['gnucash.import_dir' => $dir]);
    mkdir($dir.'/files', 0775, true);
    file_put_contents($dir.'/secret.csv', 'x');
    file_put_contents($dir.'/files/../outside.csv', 'x');
    $f = app(App\Gnucash\Import\ImportFiles::class);
    foreach (['../secret', '../../etc/passwd', '', str_repeat('g', 32), str_repeat('A', 32), str_repeat('0', 31), str_repeat('0', 33), "../outside\0"] as $bad) {
        expect($f->load($bad))->toBeNull();
        $f->forget($bad);                                              // and forgetting one deletes nothing
    }
    expect(is_file($dir.'/secret.csv'))->toBeTrue()->and(is_file($dir.'/outside.csv'))->toBeTrue();
    array_map('unlink', [$dir.'/secret.csv', $dir.'/outside.csv']);
    rmdir($dir.'/files');
    rmdir($dir);
});

it('only matches an existing transaction of exactly the same amount', function () {
    writableBook();
    $by = impByPayee(impPlan("Date,Description,Amount\n2026-01-09,Pay card,-42.18\n2026-01-09,Costco,-75.24\n2026-01-09,Refund,5.01\n"));
    expect($by['Pay card']['status'])->toBe('new')->and($by['Costco']['status'])->toBe('new')->and($by['Refund']['status'])->toBe('new');
});

it('matches within the date window and not beyond it', function () {
    writableBook();
    config(['gnucash.import_match_days' => 4]);
    // "Costco" is on 2026-01-09 for -75.25; same words, so only the distance can tell these apart
    // planned one at a time: otherwise the first line would claim the transaction and hide what the window does
    expect(impByPayee(impPlan("Date,Description,Amount\n2026-01-13,Costco,-75.25\n"))['Costco']['status'])->toBe('match')              // four days
        // five days: with an earlier line in the file the existing transaction is within the file's overall span, so only the window excludes it
        ->and(impByPayee(impPlan("Date,Description,Amount\n2026-01-08,Something unrelated,-1.00\n2026-01-14,Costco again,-75.25\n"))['Costco again']['status'])->toBe('new');
    config(['gnucash.import_match_days' => 6]);
    expect(impByPayee(impPlan("Date,Description,Amount\n2026-01-14,Costco again,-75.25\n"))['Costco again']['status'])->toBe('match');
});

it('lets one existing transaction match only one line', function () {
    writableBook();
    $rows = impPlan("Date,Description,Amount\n2026-01-05,DEPOSIT CASH,300.00\n2026-01-05,DEPOSIT CASH,300.00\n")['rows'];
    expect([$rows[0]['status'], $rows[1]['status']])->toBe(['match', 'new']);       // the second is a second deposit
});

it('prefers the closer of two candidate transactions', function () {
    $path = writableBook();
    $guid = accountGuid(IMP_CHECKING);
    // a second -42.17 "Pay card" three days later than the fixture's
    $r = app(TransactionWriter::class)->create($guid, ['date' => '2026-01-12', 'payee' => 'Pay card', 'category' => 'Liabilities:Credit Card', 'credit' => '42.17', 'num' => '', 'memo' => '', 'debit' => '']);
    $near = sqlite($path)->query("select guid from splits where tx_guid = '$r' and account_guid = '$guid'")->fetchColumn();
    $row = impPlan("Date,Description,Amount\n2026-01-11,Pay card,-42.17\n")['rows'][0];
    expect($row['status'])->toBe('match')->and($row['match']['split'])->toBe($near);      // 1 day away beats 2
});

it('suggests nothing when the evidence is split, and weighs the direction of the money', function () {
    $s = new App\Gnucash\Import\CategorySuggester;
    $s->add('coffee shop', 'aaaa', -1);
    $s->add('coffee house', 'bbbb', -1);
    expect($s->suggest('coffee', -1))->toBeNull();                              // half and half: no suggestion

    $d = new App\Gnucash\Import\CategorySuggester;
    foreach (range(1, 5) as $_) {
        $d->add('stripe payout', 'income', 1);
        $d->add('stripe fee', 'fees', -1);
    }
    expect($d->suggest('stripe', 1)['guid'])->toBe('income')->and($d->suggest('stripe', -1)['guid'])->toBe('fees');
    expect($d->suggest('totally unknown words', 1))->toBeNull();
});

it('does not let a thin vote through just because it is the highest', function () {
    $s = new App\Gnucash\Import\CategorySuggester;
    foreach (['a', 'b', 'c'] as $acct) {
        $s->add('shared word', $acct, -1);
    }
    expect($s->suggest('shared', -1))->toBeNull();                              // one third each
    $s->addLearned('shared', 'a', 50);                                          // GnuCash has learned it overwhelmingly
    expect($s->suggest('shared', -1)['guid'])->toBe('a');
});
