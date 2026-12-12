<?php

use App\Gnucash\Services\RegisterService;
use App\Gnucash\Write\BackupService;
use App\Gnucash\Write\BookLocked;
use App\Gnucash\Write\ConflictDetected;
use App\Gnucash\Write\LockManager;
use App\Gnucash\Write\TransactionWriter;
use App\Gnucash\Write\WriteRejected;
use Illuminate\Database\QueryException;

function writer(): TransactionWriter
{
    return app(TransactionWriter::class);
}

function validInput(array $over = []): array
{
    return array_merge([
        'date' => '2026-02-01', 'num' => '', 'payee' => 'Test payee', 'category' => 'Expenses:Food',
        'memo' => '', 'debit' => '', 'credit' => '12.34',
    ], $over);
}

function txRow(string $path, string $guid): array
{
    $pdo = sqlite($path);
    $tx = $pdo->query("select * from transactions where guid='$guid'")->fetch(PDO::FETCH_ASSOC);
    $splits = $pdo->query("select * from splits where tx_guid='$guid' order by value_num")->fetchAll(PDO::FETCH_ASSOC);
    $slots = $pdo->query("select * from slots where obj_guid='$guid'")->fetchAll(PDO::FETCH_ASSOC);

    return [$tx, $splits, $slots];
}

// ---------------------------------------------------------------- create

it('creates a transaction laid out exactly like GnuCash lays it out', function () {
    $path = writableBook();
    $checking = accountGuid('Assets:Current Assets:Checking');
    $food = accountGuid('Expenses:Food');
    $before = gmdate('Y-m-d H:i:s');

    $guid = writer()->create($checking, validInput(['payee' => "Joe's Diner", 'memo' => 'lunch', 'num' => '55', 'credit' => '12.34']));
    [$tx, $splits, $slots] = txRow($path, $guid);

    expect($guid)->toMatch('/^[0-9a-f]{32}$/');
    expect($tx)->toMatchArray(['num' => '55', 'description' => "Joe's Diner", 'post_date' => '2026-02-01 10:59:00']);
    expect($tx['enter_date'])->toMatch('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/')->and($tx['enter_date'] >= $before)->toBeTrue();

    expect($splits)->toHaveCount(2);
    [$out, $in] = $splits;   // ordered by value_num: the negative (credit) one first
    expect($out)->toMatchArray(['account_guid' => $checking, 'value_num' => -1234, 'value_denom' => 100, 'quantity_num' => -1234, 'quantity_denom' => 100, 'memo' => 'lunch', 'action' => '', 'reconcile_state' => 'n', 'reconcile_date' => '1970-01-01 00:00:00']);
    expect($in)->toMatchArray(['account_guid' => $food, 'value_num' => 1234, 'value_denom' => 100, 'quantity_num' => 1234, 'quantity_denom' => 100, 'memo' => '', 'action' => '', 'reconcile_state' => 'n']);
    expect($out['lot_guid'])->toBeNull()->and($in['lot_guid'])->toBeNull();
    expect($out['guid'])->toMatch('/^[0-9a-f]{32}$/')->and($out['guid'])->not->toBe($in['guid']);

    expect($slots)->toHaveCount(1);
    expect($slots[0])->toMatchArray(['name' => 'date-posted', 'slot_type' => 10, 'gdate_val' => '20260201', 'int64_val' => 0, 'timespec_val' => '1970-01-01 00:00:00', 'numeric_val_num' => 0, 'numeric_val_denom' => 1]);
    expect($slots[0]['string_val'])->toBeNull();
});

it('moves balances by exactly the entered amount, in the right direction', function () {
    writableBook();
    $before = balancesNow();
    writer()->create(accountGuid('Assets:Current Assets:Checking'), validInput(['debit' => '100.05', 'credit' => '', 'category' => 'Income:Sales']));
    $after = balancesNow();

    expect(amt($after['Assets:Current Assets:Checking'])->sub(amt($before['Assets:Current Assets:Checking']))->toDecimal(2))->toBe('100.05');
    expect(amt($after['Income:Sales'])->sub(amt($before['Income:Sales']))->toDecimal(2))->toBe('-100.05');
    expect(array_sum(array_map(fn ($v) => (float) $v, $after)))->toEqualWithDelta(0.0, 0.0001);
});

it('shows the new transaction in the register in the right place with the right running balance', function () {
    writableBook();
    $checking = accountGuid('Assets:Current Assets:Checking');
    writer()->create($checking, validInput(['date' => '2026-01-10', 'payee' => 'Between', 'category' => 'Expenses:Food', 'credit' => '10.00']));
    $rows = collect(app(RegisterService::class)->forAccount($checking)->rows);

    $i = $rows->search(fn ($r) => $r->description === 'Between');
    expect($i)->not->toBeFalse();
    expect($rows[$i - 1]->date <= '2026-01-10')->toBeTrue()->and($rows[$i + 1]->date >= '2026-01-10')->toBeTrue();
    // Running balance chains through the new row to the same final balance as before, minus 10.00.
    $final = amt(end(golden()['registers']['Assets:Current Assets:Checking'])['running'])->sub(amt('10.00'));
    expect($rows->last()->running->equals($final))->toBeTrue();
});

it('releases its lock and leaves a usable backup after a write', function () {
    $path = writableBook();
    $pre = balancesNow();
    writer()->create(accountGuid('Assets:Current Assets:Checking'), validInput());

    expect(app(LockManager::class)->holders())->toBe([]);
    $backups = app(BackupService::class)->list();
    expect($backups)->toHaveCount(1);

    // The backup is a valid book holding the PRE-write state.
    $bk = sqlite($backups[0]);
    expect((int) $bk->query('select count(*) from transactions')->fetchColumn())->toBe(11);
    expect((int) sqlite($path)->query('select count(*) from transactions')->fetchColumn())->toBe(12);
});

// ---------------------------------------------------------------- validation: nothing is written

it('rejects bad input without touching the book, taking a backup or leaving a lock', function (array $override, string $field) {
    $path = writableBook();
    $digest = bookDigest($path);

    try {
        writer()->create(accountGuid('Assets:Current Assets:Checking'), validInput($override));
        $this->fail('expected WriteRejected');
    } catch (WriteRejected $e) {
        expect($e->errors)->toHaveKey($field);
    }

    expect(bookDigest($path))->toBe($digest);
    expect(app(BackupService::class)->list())->toBe([]);
})->with([
    'bad date' => [['date' => '2026-02-30'], 'date'],
    'garbage date' => [['date' => 'tomorrow'], 'date'],
    'year too old' => [['date' => '1969-12-31'], 'date'],
    'zero amount' => [['credit' => '0.00'], 'credit'],
    'negative amount' => [['credit' => '-5'], 'credit'],
    'no amount' => [['credit' => ''], 'debit'],
    'both columns' => [['debit' => '1', 'credit' => '2'], 'debit'],
    'three decimals' => [['credit' => '1.234'], 'credit'],
    'not a number' => [['credit' => 'twelve'], 'credit'],
    'huge amount' => [['credit' => '9999999999999999'], 'credit'],
    'blank category' => [['category' => ''], 'category'],
    'unknown category' => [['category' => 'Expenses:Nope'], 'category'],
    'placeholder category' => [['category' => 'Expenses'], 'category'],
    'same account' => [['category' => 'Assets:Current Assets:Checking'], 'category'],
    'overlong payee' => [['payee' => str_repeat('x', 1001)], 'payee'],
    'overlong memo' => [['memo' => str_repeat('x', 1001)], 'memo'],
    'overlong num' => [['num' => str_repeat('1', 101)], 'num'],
]);

it('collects every problem at once', function () {
    writableBook();
    try {
        writer()->create(accountGuid('Assets:Current Assets:Checking'), validInput(['date' => 'x', 'category' => '', 'credit' => '']));
    } catch (WriteRejected $e) {
        expect(array_keys($e->errors))->toEqualCanonicalizing(['date', 'category', 'debit']);
    }
});

it('rejects a placeholder as the viewed account', function () {
    writableBook();
    writer()->create(accountGuid('Assets'), validInput());
})->throws(WriteRejected::class);

it('accepts thousands separators and trims and cleans text', function () {
    $path = writableBook();
    $guid = writer()->create(accountGuid('Assets:Current Assets:Checking'), validInput(['credit' => '1,234.50', 'payee' => "  Multi\nLine\tPayee  "]));
    [$tx, $splits] = txRow($path, $guid);
    expect($tx['description'])->toBe('Multi Line Payee')->and($splits[0]['value_num'])->toBe(-123450);
});

// ---------------------------------------------------------------- update

it('edits a transaction: all fields, the date-posted slot, and the other split', function () {
    $path = writableBook();
    $checking = accountGuid('Assets:Current Assets:Checking');
    $guid = writer()->create($checking, validInput());
    [$tx0, $s0] = txRow($path, $guid);
    $own = collect($s0)->firstWhere('account_guid', $checking)['guid'];

    writer()->update($own, writer()->fingerprint($guid), validInput([
        'date' => '2026-03-05', 'num' => '7', 'payee' => 'Renamed', 'category' => 'Expenses:Supplies',
        'memo' => 'new memo', 'debit' => '50.00', 'credit' => '',
    ]));
    [$tx, $splits, $slots] = txRow($path, $guid);

    expect($tx)->toMatchArray(['num' => '7', 'description' => 'Renamed', 'post_date' => '2026-03-05 10:59:00', 'enter_date' => $tx0['enter_date']]);
    $byAcc = collect($splits)->keyBy('account_guid');
    expect($byAcc[$checking])->toMatchArray(['value_num' => 5000, 'quantity_num' => 5000, 'memo' => 'new memo']);
    expect($byAcc[accountGuid('Expenses:Supplies')])->toMatchArray(['value_num' => -5000, 'quantity_num' => -5000]);
    expect($byAcc->has(accountGuid('Expenses:Food')))->toBeFalse();
    expect($slots)->toHaveCount(1)->and($slots[0]['gdate_val'])->toBe('20260305');
});

it('keeps the cleared state when editing', function () {
    $path = writableBook();
    $checking = accountGuid('Assets:Current Assets:Checking');
    $guid = writer()->create($checking, validInput());
    $own = collect(txRow($path, $guid)[1])->firstWhere('account_guid', $checking)['guid'];
    writer()->setCleared($own, true);
    writer()->update($own, writer()->fingerprint($guid), validInput(['credit' => '1.00']));
    expect(collect(txRow($path, $guid)[1])->firstWhere('guid', $own)['reconcile_state'])->toBe('c');
});

it('rejects an edit when the transaction changed since it was loaded', function () {
    $path = writableBook();
    $checking = accountGuid('Assets:Current Assets:Checking');
    $guid = writer()->create($checking, validInput());
    $own = collect(txRow($path, $guid)[1])->firstWhere('account_guid', $checking)['guid'];
    $stale = writer()->fingerprint($guid);

    sqlite($path)->exec("update transactions set description='changed by GnuCash' where guid='$guid'");
    $digest = bookDigest($path);

    expect(fn () => writer()->update($own, $stale, validInput()))->toThrow(ConflictDetected::class);
    expect(bookDigest($path))->toBe($digest);
    expect(app(LockManager::class)->holders())->toBe([]);
});

it('refuses to edit split, reconciled or missing transactions', function () {
    $path = writableBook();
    $checking = accountGuid('Assets:Current Assets:Checking');

    // 3-split transaction from the fixture ("Costco")
    $pdo = sqlite($path);
    $costco = $pdo->query("select guid from transactions where description='Costco'")->fetchColumn();
    $own = $pdo->query("select guid from splits where tx_guid='$costco' and account_guid='$checking'")->fetchColumn();
    expect(fn () => writer()->update($own, writer()->fingerprint($costco), validInput()))
        ->toThrow(WriteRejected::class, 'two-split');

    // reconciled (y)
    $guid = writer()->create($checking, validInput());
    $own2 = collect(txRow($path, $guid)[1])->firstWhere('account_guid', $checking)['guid'];
    $pdo->exec("update splits set reconcile_state='y' where guid='$own2'");
    expect(fn () => writer()->update($own2, writer()->fingerprint($guid), validInput()))
        ->toThrow(WriteRejected::class, 'reconciled');

    // missing
    expect(fn () => writer()->update(str_repeat('0', 32), 'x', validInput()))->toThrow(WriteRejected::class);
});

// ---------------------------------------------------------------- delete

it('deletes the transaction, its splits and its slots, and nothing else', function () {
    $path = writableBook();
    $checking = accountGuid('Assets:Current Assets:Checking');
    $keep = writer()->create($checking, validInput(['payee' => 'keep me']));
    $gone = writer()->create($checking, validInput(['payee' => 'delete me']));
    sqlite($path)->exec("insert into slots (obj_guid,name,slot_type,int64_val,string_val,timespec_val,numeric_val_num,numeric_val_denom) values ('$gone','assoc_uri',4,0,'x.jpg','1970-01-01 00:00:00',0,1)");
    $before = balancesNow();

    writer()->delete($gone, writer()->fingerprint($gone));
    [$tx, $splits, $slots] = txRow($path, $gone);
    expect($tx)->toBeFalse()->and($splits)->toBe([])->and($slots)->toBe([]);
    expect(txRow($path, $keep)[0])->not->toBeFalse();
    expect(txRow($path, $keep)[1])->toHaveCount(2)->and(txRow($path, $keep)[2])->toHaveCount(1);
    expect(balancesNow()['Assets:Current Assets:Checking'])->toBe(amt($before['Assets:Current Assets:Checking'])->add(amt('12.34'))->toDecimal(2));
    expect((int) sqlite($path)->query("select count(*) from slots where obj_guid not in (select guid from transactions) and obj_guid not in (select guid from accounts) and obj_guid not in (select guid from splits) and obj_guid not in (select guid from books)")->fetchColumn())->toBe(0);
});

it('can delete a multi-split transaction', function () {
    $path = writableBook();
    $costco = sqlite($path)->query("select guid from transactions where description='Costco'")->fetchColumn();
    writer()->delete($costco, writer()->fingerprint($costco));
    expect(txRow($path, $costco)[1])->toBe([]);
});

it('refuses to delete reconciled or changed transactions', function () {
    $path = writableBook();
    $checking = accountGuid('Assets:Current Assets:Checking');
    $guid = writer()->create($checking, validInput());
    $own = collect(txRow($path, $guid)[1])->firstWhere('account_guid', $checking)['guid'];

    $stale = writer()->fingerprint($guid);
    sqlite($path)->exec("update splits set memo='x' where guid='$own'");
    expect(fn () => writer()->delete($guid, $stale))->toThrow(ConflictDetected::class);

    sqlite($path)->exec("update splits set reconcile_state='y' where guid='$own'");
    expect(fn () => writer()->delete($guid, writer()->fingerprint($guid)))->toThrow(WriteRejected::class, 'reconciled');
    expect(txRow($path, $guid)[0])->not->toBeFalse();
});

// ---------------------------------------------------------------- cleared toggle

it('toggles cleared state and stamps or resets the reconcile date', function () {
    $path = writableBook();
    $checking = accountGuid('Assets:Current Assets:Checking');
    $guid = writer()->create($checking, validInput());
    $own = collect(txRow($path, $guid)[1])->firstWhere('account_guid', $checking)['guid'];

    writer()->setCleared($own, true);
    $s = sqlite($path)->query("select reconcile_state, reconcile_date from splits where guid='$own'")->fetch(PDO::FETCH_ASSOC);
    expect($s['reconcile_state'])->toBe('c')->and(abs(strtotime($s['reconcile_date'].' UTC') - time()))->toBeLessThan(30);

    writer()->setCleared($own, false);
    $s = sqlite($path)->query("select reconcile_state, reconcile_date from splits where guid='$own'")->fetch(PDO::FETCH_ASSOC);
    expect($s)->toBe(['reconcile_state' => 'n', 'reconcile_date' => '1970-01-01 00:00:00']);
});

it('will not change a reconciled split', function () {
    $path = writableBook();
    $y = sqlite($path)->query("select guid from splits where reconcile_state='c' limit 1")->fetchColumn();
    sqlite($path)->exec("update splits set reconcile_state='y' where guid='$y'");
    expect(fn () => writer()->setCleared($y, false))->toThrow(WriteRejected::class);
    expect(sqlite($path)->query("select reconcile_state from splits where guid='$y'")->fetchColumn())->toBe('y');
});

// ---------------------------------------------------------------- locking, switches, safety nets

it('refuses to write while another process holds the lock, changing nothing', function () {
    $path = writableBook();
    sqlite($path)->exec("insert into gnclock values ('desktop', 4242)");
    $digest = bookDigest($path);

    expect(fn () => writer()->create(accountGuid('Assets:Current Assets:Checking'), validInput()))->toThrow(BookLocked::class);
    expect(bookDigest($path))->toBe($digest);
    expect(app(BackupService::class)->list())->toBe([]);
    expect(writer()->unavailableReason())->toContain('desktop pid 4242')->toContain('gnucash:unlock');
});

it('refuses to write when GNUCASH_WRITABLE is off', function () {
    $path = writableBook();
    config(['gnucash.writable' => false]);
    $digest = bookDigest($path);
    expect(writer()->unavailableReason())->toContain('turned off');
    expect(fn () => writer()->create(accountGuid('Assets:Current Assets:Checking'), validInput()))->toThrow(WriteRejected::class);
    expect(bookDigest($path))->toBe($digest);
});

it('reports editing as available on a clean writable book', function () {
    writableBook();
    expect(writer()->unavailableReason())->toBeNull();
});

it('rolls back completely and releases the lock if the write fails half way', function () {
    $path = writableBook();
    sqlite($path)->exec('alter table slots rename to slots_gone');   // date-posted insert will fail after tx+splits were written
    $count = fn () => (int) sqlite($path)->query('select count(*) from transactions')->fetchColumn() * 1000 + (int) sqlite($path)->query('select count(*) from splits')->fetchColumn();
    $before = $count();

    expect(fn () => writer()->create(accountGuid('Assets:Current Assets:Checking'), validInput()))->toThrow(QueryException::class);

    expect($count())->toBe($before);
    expect((int) sqlite($path)->query('select count(*) from gnclock')->fetchColumn())->toBe(0);
});

it('never writes to the real book while testing', function () {
    $real = base_path('storage/gnucash/book.gnucash');
    if (! is_file($real)) {
        $this->markTestSkipped('no real book present');
    }
    useBook($real);
    config(['gnucash.writable' => true]);
    $hash = hash_file('sha256', $real);

    expect(fn () => writer()->setCleared(str_repeat('a', 32), true))->toThrow(LogicException::class, 'real book');
    expect(hash_file('sha256', $real))->toBe($hash);
});

// ---------------------------------------------------------------- backups & unlock

it('takes one backup per interval, and a new one when forced', function () {
    writableBook();
    $acct = accountGuid('Assets:Current Assets:Checking');
    writer()->create($acct, validInput());
    writer()->create($acct, validInput());
    expect(app(BackupService::class)->list())->toHaveCount(1);

    app(BackupService::class)->ensureRecent(force: true);
    expect(app(BackupService::class)->list())->toHaveCount(2);
});

it('prunes old backups beyond the keep limit', function () {
    writableBook();
    config(['gnucash.backup_keep' => 2]);
    foreach (range(1, 4) as $_) {
        app(BackupService::class)->ensureRecent(force: true);
    }
    expect(app(BackupService::class)->list())->toHaveCount(2);
});

it('unlock refuses to guess and removes only the exact stale lock', function () {
    $path = writableBook();
    sqlite($path)->exec("insert into gnclock values ('otherhost', 859)");
    sqlite($path)->exec("insert into gnclock values ('other', 1)");

    $this->artisan('gnucash:unlock')->assertFailed();
    $this->artisan('gnucash:unlock', ['--host' => 'otherhost', '--pid' => 999])->assertFailed();
    expect((int) sqlite($path)->query('select count(*) from gnclock')->fetchColumn())->toBe(2);

    $this->artisan('gnucash:unlock', ['--host' => 'otherhost', '--pid' => 859])->assertSuccessful();
    expect(sqlite($path)->query('select hostname from gnclock')->fetchAll(PDO::FETCH_COLUMN))->toBe(['other']);
    expect(app(BackupService::class)->list())->toHaveCount(1);   // backed up first
});

it('fingerprint is stable until something changes', function () {
    $path = writableBook();
    $guid = sqlite($path)->query("select guid from transactions where description='Costco'")->fetchColumn();
    $a = writer()->fingerprint($guid);
    expect(writer()->fingerprint($guid))->toBe($a);
    sqlite($path)->exec("update transactions set num='9' where guid='$guid'");
    expect(writer()->fingerprint($guid))->not->toBe($a);
    expect(writer()->fingerprint('nope'))->toBe('');
});
