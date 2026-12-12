<?php

use App\Gnucash\Reconcile\ReconcileService;
use App\Gnucash\Write\BookLocked;
use App\Gnucash\Write\ConflictDetected;
use App\Gnucash\Write\ReconcileWriter;
use App\Gnucash\Write\WriteRejected;

const REC_CHECKING = 'Assets:Current Assets:Checking';
const REC_CARD = 'Liabilities:Credit Card';

function recLoad(string $account = REC_CHECKING): array
{
    return app(ReconcileService::class)->load(accountGuid($account));
}

/** split guids of an account's unreconciled lines, keyed by description (these fixture descriptions are unique per account) */
function recGuids(string $account = REC_CHECKING): array
{
    return collect(recLoad($account)['rows'])->pluck('g', 'desc')->all();
}

function recApply(array $checked, string $ending, bool $finish, string $date = '2026-01-31', string $account = REC_CHECKING, ?string $token = null): array
{
    return app(ReconcileWriter::class)->apply(accountGuid($account), $token ?? recLoad($account)['token'], $date, $ending, $checked, $finish);
}

function recStates(string $path, string $account = REC_CHECKING): array
{
    $rows = sqlite($path)->query("select t.description d, s.reconcile_state st, s.reconcile_date rd from splits s join transactions t on t.guid = s.tx_guid where s.account_guid = '".accountGuid($account)."'")->fetchAll(PDO::FETCH_ASSOC);

    return collect($rows)->mapWithKeys(fn ($r) => [$r['d'] => [$r['st'], $r['rd']]])->all();
}

// --- what the page works with --------------------------------------------------------------------------------------

it('lists the unreconciled splits, oldest first, in the account\'s smallest unit', function () {
    writableBook();
    $d = recLoad();
    expect(array_column($d['rows'], 'desc'))->toBe(['Opening balance', 'Deposit cash', 'Costco', 'Pay card', 'Mystery deposit', 'Refund'])
        ->and(array_column($d['rows'], 'a'))->toBe([100000, 30000, -7525, -4217, 1999, 500])
        ->and(array_column($d['rows'], 's'))->toBe(['c', 'c', 'n', 'n', 'n', 'n'])
        ->and($d['start'])->toBe(0)->and($d['reconciledCount'])->toBe(0)->and($d['scale'])->toBe(2);
});

it('has a token that changes with anything the page shows', function () {
    $path = writableBook();
    $t = recLoad()['token'];
    expect(recLoad()['token'])->toBe($t);
    sqlite($path)->exec("update splits set reconcile_state = 'c' where guid = '".recGuids()['Refund']."'");
    expect(recLoad()['token'])->not->toBe($t);
});

it('refuses placeholder, root and unknown accounts', function (string $name) {
    writableBook();
    $guid = $name === 'unknown' ? str_repeat('0', 32) : accountGuid($name);
    expect(fn () => app(ReconcileService::class)->load($guid))->toThrow(WriteRejected::class);
})->with(['Assets', 'unknown']);

it('counts what is already reconciled as the starting balance', function () {
    $path = writableBook();
    sqlite($path)->exec("update splits set reconcile_state = 'y', reconcile_date = '2026-01-05 10:59:00' where guid in ('".recGuids()['Opening balance']."', '".recGuids()['Deposit cash']."')");
    $d = recLoad();
    expect($d['start'])->toBe(130000)->and($d['reconciledCount'])->toBe(2)->and(array_column($d['rows'], 'desc'))->not->toContain('Opening balance');
});

// --- finishing -----------------------------------------------------------------------------------------------------

it('marks the ticked splits reconciled, dated the statement date, and changes no balance', function () {
    $path = writableBook();
    $balances = balancesNow();
    $untouched = recStates($path);
    $g = recGuids();
    $r = recApply([$g['Opening balance'], $g['Deposit cash'], $g['Costco'], $g['Pay card']], '1,182.58', true);
    expect($r)->toBe(['reconciled' => 4, 'cleared' => 0, 'unmarked' => 0]);

    $s = recStates($path);
    expect($s['Opening balance'])->toBe(['y', '2026-01-31 10:59:00'])->and($s['Deposit cash'][0])->toBe('y')
        ->and($s['Costco'])->toBe(['y', '2026-01-31 10:59:00'])->and($s['Pay card'][0])->toBe('y')
        ->and($s['Mystery deposit'])->toBe($untouched['Mystery deposit'])->and($s['Refund'])->toBe($untouched['Refund'])       // not ticked: untouched
        ->and(balancesNow())->toBe($balances);
    // the next reconciliation starts from what was just reconciled
    $d = recLoad();
    expect($d['start'])->toBe(118258)->and(array_column($d['rows'], 'desc'))->toBe(['Mystery deposit', 'Refund']);
    expect(glob(config('gnucash.backup_dir').'/*'))->not->toBe([]);                       // backed up first
    expect(sqlite($path)->query('pragma integrity_check')->fetchColumn())->toBe('ok');
});

it('will not finish while the difference is not zero, and writes nothing', function (string $ending) {
    $path = writableBook();
    $digest = bookDigest($path);
    $g = recGuids();
    expect(fn () => recApply([$g['Opening balance'], $g['Deposit cash']], $ending, true))->toThrow(WriteRejected::class, 'difference is not zero');
    expect(bookDigest($path))->toBe($digest);
})->with(['too high' => ['1,300.01'], 'too low' => ['1299.99'], 'zero' => ['0'], 'wrong sign' => ['-1300.00']]);

it('finishes at a zero difference however the amount is written', function (string $ending) {
    writableBook();
    $g = recGuids();
    expect(recApply([$g['Opening balance'], $g['Deposit cash']], $ending, true)['reconciled'])->toBe(2);
})->with(['plain' => ['1300.00'], 'grouped' => ['1,300.00'], 'dollar' => ['$1,300'], 'padded' => ['  1300.0  ']]);

it('refuses a missing or unreadable ending balance when finishing', function (string $ending) {
    writableBook();
    $g = recGuids();
    expect(fn () => recApply([$g['Deposit cash']], $ending, true))->toThrow(WriteRejected::class);
})->with(['empty' => [''], 'words' => ['lots'], 'too many decimals' => ['300.001']]);

it('never un-clears anything when finishing: what was not ticked stays as it was', function () {
    $path = writableBook();
    $g = recGuids();
    recApply([$g['Deposit cash']], '300.00', true);
    $s = recStates($path);
    expect($s['Deposit cash'][0])->toBe('y')->and($s['Opening balance'][0])->toBe('c');      // still cleared
});

it('treats a liability the way its statement does: the balance owed is positive', function () {
    $path = writableBook();
    $g = recGuids(REC_CARD);
    // card: Groceries +42.17 charge, Pay card -42.17 payment, two numbered charges 9.00 and 10.00 => owes 19.00
    expect(fn () => recApply(array_values($g), '-19.00', true, '2026-01-31', REC_CARD))->toThrow(WriteRejected::class, 'difference');
    $r = recApply(array_values($g), '19.00', true, '2026-01-31', REC_CARD);
    expect($r['reconciled'])->toBe(count($g))->and(array_unique(array_column(recStates($path, REC_CARD), 0)))->toBe(['y']);
});

// --- saving progress -----------------------------------------------------------------------------------------------

it('saves progress: ticked become cleared, and un-ticked cleared ones go back to not cleared', function () {
    $path = writableBook();
    $g = recGuids();
    $r = recApply([$g['Deposit cash'], $g['Costco']], '', false);          // Opening balance was c and is now un-ticked
    expect($r)->toBe(['reconciled' => 0, 'cleared' => 1, 'unmarked' => 1]);
    $s = recStates($path);
    expect($s['Costco'][0])->toBe('c')->and($s['Costco'][1])->not->toBe('1970-01-01 00:00:00')
        ->and($s['Opening balance'])->toBe(['n', '1970-01-01 00:00:00'])->and($s['Deposit cash'][0])->toBe('c');
});

it('does not need an ending balance to save progress, but rejects one it cannot read', function () {
    writableBook();
    $g = recGuids();
    expect(recApply([$g['Costco']], '', false)['cleared'])->toBe(1);
    expect(fn () => recApply([$g['Refund']], 'many', false))->toThrow(WriteRejected::class);
});

it('leaves cleared splits after the statement date alone when saving progress', function () {
    $path = writableBook();
    $g = recGuids();
    sqlite($path)->exec("update splits set reconcile_state = 'c' where guid = '{$g['Costco']}'");     // dated 2026-01-09
    recApply([$g['Opening balance'], $g['Deposit cash']], '', false, '2026-01-08');
    expect(recStates($path)['Costco'][0])->toBe('c');
});

// --- what is refused -----------------------------------------------------------------------------------------------

it('refuses to tick a transaction dated after the statement date', function () {
    $path = writableBook();
    $digest = bookDigest($path);
    $g = recGuids();
    expect(fn () => recApply([$g['Costco']], '', false, '2026-01-08'))->toThrow(WriteRejected::class, 'after the statement date');
    expect(bookDigest($path))->toBe($digest);
});

it('refuses a split that is not an unreconciled split of this account, and writes nothing at all', function () {
    $path = writableBook();
    $digest = bookDigest($path);
    $g = recGuids();
    $other = recGuids('Assets:Current Assets:Cash');
    expect(fn () => recApply([$g['Costco'], reset($other)], '', false))->toThrow(WriteRejected::class, 'not an unreconciled split')
        ->and(bookDigest($path))->toBe($digest);
});

it('ignores ticked values that are not split ids', function () {
    $path = writableBook();
    $g = recGuids();
    $r = recApply(['../etc', '', 'ZZZ', $g['Costco'], $g['Costco']], '', false);
    expect($r['cleared'])->toBe(1);
});

it('refuses a bad statement date', function (string $date) {
    writableBook();
    expect(fn () => recApply([], '', false, $date))->toThrow(WriteRejected::class, 'valid statement date');
})->with(['', '2026-02-30', '31/01/2026', '1969-12-31', 'soon']);

it('refuses a page that is out of date, and writes nothing', function () {
    $path = writableBook();
    $g = recGuids();
    $token = recLoad()['token'];
    sqlite($path)->exec("update splits set reconcile_state = 'c' where guid = '{$g['Refund']}'");      // changed elsewhere after the page opened
    $digest = bookDigest($path);
    expect(fn () => recApply([$g['Costco']], '', false, '2026-01-31', REC_CHECKING, $token))->toThrow(ConflictDetected::class, 'Reload the page')
        ->and(bookDigest($path))->toBe($digest);
});

it('cannot reconcile the same splits twice', function () {
    writableBook();
    $g = recGuids();
    $token = recLoad()['token'];
    recApply([$g['Opening balance'], $g['Deposit cash']], '1300.00', true);
    expect(fn () => recApply([$g['Opening balance'], $g['Deposit cash']], '1300.00', true, '2026-01-31', REC_CHECKING, $token))->toThrow(ConflictDetected::class);
});

it('refuses to write to a read-only or locked book', function () {
    $path = writableBook();
    $g = recGuids();
    config(['gnucash.writable' => false]);
    expect(fn () => recApply([$g['Costco']], '', false))->toThrow(WriteRejected::class, 'turned off');
    config(['gnucash.writable' => true]);
    sqlite($path)->exec("insert into gnclock (Hostname, PID) values ('otherhost', 4242)");
    $digest = bookDigest($path);
    expect(fn () => recApply([$g['Costco']], '', false))->toThrow(BookLocked::class)->and(bookDigest($path))->toBe($digest);
    expect(app(ReconcileWriter::class)->unavailableReason())->toContain('locked by otherhost');
});

it('refuses an account that is not in a currency (stock, fund), where "amount" and "value" differ', function () {
    $path = writableBook();
    $pdo = sqlite($path);
    $pdo->exec("insert into commodities (guid, namespace, mnemonic, fullname, cusip, fraction, quote_flag, quote_source, quote_tz) values ('".str_repeat('a', 32)."', 'NASDAQ', 'ACME', 'Acme Corp', '', 10000, 0, '', '')");
    $pdo->exec("update accounts set commodity_guid = '".str_repeat('a', 32)."' where guid = '".accountGuid(REC_CHECKING)."'");
    $digest = bookDigest($path);

    expect(fn () => recLoad())->toThrow(WriteRejected::class, 'currency');
    $this->get(route('reconcile', accountGuid(REC_CHECKING)))->assertNotFound();
    expect(bookDigest($path))->toBe($digest);
});
