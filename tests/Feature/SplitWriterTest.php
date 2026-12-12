<?php

use App\Gnucash\Services\AccountTree;
use App\Gnucash\Services\RegisterService;
use App\Gnucash\Write\BookLocked;
use App\Gnucash\Write\ConflictDetected;
use App\Gnucash\Write\SplitTransactionValidator;
use App\Gnucash\Write\TransactionWriter;
use App\Gnucash\Write\WriteRejected;

const CHECKING = 'Assets:Current Assets:Checking';
const CASH = 'Assets:Current Assets:Cash';
const FOOD = 'Expenses:Food';
const SUPPLIES = 'Expenses:Supplies';
const SALES = 'Income:Sales';

function sw(): TransactionWriter
{
    return app(TransactionWriter::class);
}

/** One line of a split form. */
function ln(string $account, string $debit = '', string $credit = '', string $memo = '', ?string $guid = null): array
{
    return ['guid' => $guid, 'account' => $account, 'memo' => $memo, 'debit' => $debit, 'credit' => $credit];
}

function splitForm(array $lines, array $over = []): array
{
    return array_merge(['date' => '2026-03-05', 'num' => '', 'payee' => 'Big shop', 'lines' => $lines], $over);
}

/** The standard balanced three-line purchase: 100.00 out of checking, 60.00 food, 40.00 supplies. */
function threeLines(): array
{
    return [ln(CHECKING, '', '100.00'), ln(FOOD, '60.00'), ln(SUPPLIES, '40.00')];
}

function rejection(callable $f): array
{
    try {
        $f();
    } catch (WriteRejected $e) {
        return $e->errors;
    }
    throw new RuntimeException('expected WriteRejected');
}

function validateSplit(array $input, ?string $must = null)
{
    return app(SplitTransactionValidator::class)->validate($input, app(AccountTree::class)->load(), $must);
}

function splitRows(string $path, string $tx): array
{
    return sqlite($path)->query("select s.*, a.name as acct from splits s join accounts a on a.guid=s.account_guid where s.tx_guid='$tx' order by s.value_num, s.guid")->fetchAll(PDO::FETCH_ASSOC);
}

function addSlot(string $path, string $obj, string $name, string $val): void
{
    sqlite($path)->exec("insert into slots (obj_guid,name,slot_type,int64_val,string_val,timespec_val,numeric_val_num,numeric_val_denom) values ('$obj','$name',4,0,'$val','1970-01-01 00:00:00',0,1)");
}

// =================================================================== validation

describe('validation', function () {
    beforeEach(fn () => useBook(fixturePath()));

    it('accepts a balanced three-line transaction and returns exact numerators', function () {
        $v = validateSplit(splitForm(threeLines()), accountGuid(CHECKING));
        expect($v->denom)->toBe(100)->and($v->date)->toBe('2026-03-05')->and($v->description)->toBe('Big shop');
        expect(array_column($v->lines, 'num'))->toBe([-10000, 6000, 4000]);
        expect(array_sum(array_column($v->lines, 'num')))->toBe(0);
        expect($v->lines[0]['account'])->toBe(accountGuid(CHECKING));
    });

    it('drops completely blank lines and counts the rest', function () {
        $v = validateSplit(splitForm([ln(CHECKING, '', '10.00'), ln('', '', '', ''), ln(FOOD, '10.00'), ln('')]));
        expect($v->lines)->toHaveCount(2);
    });

    it('tolerates thousands separators and surrounding spaces', function () {
        $v = validateSplit(splitForm([ln(CHECKING, '', ' 1,250.50 '), ln(FOOD, '1,250.50')]));
        expect(array_column($v->lines, 'num'))->toBe([-125050, 125050]);
    });

    it('allows the same account on more than one line', function () {
        $v = validateSplit(splitForm([ln(CHECKING, '', '30.00'), ln(FOOD, '10.00'), ln(FOOD, '20.00')]));
        expect($v->lines)->toHaveCount(3);
    });

    it('reports the exact difference when debits and credits are not equal', function () {
        $e = rejection(fn () => validateSplit(splitForm([ln(CHECKING, '', '100.00'), ln(FOOD, '60.00'), ln(SUPPLIES, '39.99')])));
        expect($e)->toHaveKey('lines')->and($e['lines'])->toBe('Debits 99.99 and credits 100.00 differ by 0.01. They must be equal.');
    });

    it('requires at least two lines', function (array $lines) {
        $e = rejection(fn () => validateSplit(splitForm($lines)));
        expect($e['lines'])->toBe('A transaction needs at least two lines.');
    })->with([
        'none' => [[]],
        'only blanks' => [[ln(''), ln('')]],
        'one line' => [[ln(CHECKING, '', '5.00')]],
    ]);

    it('rejects a form with no lines array at all', function () {
        $e = rejection(fn () => validateSplit(['date' => '2026-03-05', 'payee' => 'x']));
        expect($e['lines'])->toBe('Add at least two lines.');
    });

    it('marks each bad line with its own key and a numbered message', function () {
        $e = rejection(fn () => validateSplit(splitForm([
            ln('Nope:Nothing', '5.00'),         // 0: unknown account
            ln('Assets', '5.00'),               // 1: placeholder
            ln(FOOD, '5.00', '5.00'),           // 2: both columns
            ln(FOOD),                           // 3: account but no amount
            ln(FOOD, '0.00'),                   // 4: zero
            ln(FOOD, '-3.00'),                  // 5: negative
            ln(FOOD, '1.234'),                  // 6: too many decimals
            ln(FOOD, 'twelve'),                 // 7: not a number
            ln('', '5.00'),                     // 8: amount with no account
        ])));
        expect($e['lines.0.account'])->toBe('Line 1: No account with that exact name.');
        expect($e['lines.1.account'])->toBe('Line 2: That account is a placeholder; pick one of its sub-accounts.');
        expect($e['lines.2.debit'])->toBe('Line 3: Enter an amount in one column only.');
        expect($e['lines.3.debit'])->toBe('Line 4: Enter an amount.');
        expect($e['lines.4.debit'])->toBe('Line 5: Amount cannot be zero.');
        expect($e['lines.5.debit'])->toContain('Line 6: Enter a positive amount');
        expect($e['lines.6.debit'])->toBe('Line 7: This account allows at most 2 decimal places.');
        expect($e['lines.7.debit'])->toBe('Line 8: Enter a plain number such as 12.34.');
        expect($e['lines.8.account'])->toBe('Line 9: Choose an account.');
    });

    it('reports header and line problems together', function () {
        $e = rejection(fn () => validateSplit(splitForm([ln(FOOD, '5.00'), ln('Nope', '5.00')], ['date' => '2026-02-30'])));
        expect($e)->toHaveKeys(['date', 'lines.1.account']);
    });

    it('limits the number of lines', function () {
        $lines = array_fill(0, SplitTransactionValidator::MAX_LINES + 1, ln(FOOD, '1.00'));
        expect(rejection(fn () => validateSplit(splitForm($lines)))['lines'])->toContain('at most 100 lines');
    });

    it('refuses overlong memos and payees', function () {
        $e = rejection(fn () => validateSplit(splitForm([ln(FOOD, '1.00', '', str_repeat('m', 1001)), ln(CHECKING, '', '1.00')], ['payee' => str_repeat('p', 1001)])));
        expect($e)->toHaveKeys(['payee', 'lines.0.memo']);
    });

    it('requires a line for the register a new transaction is entered from', function () {
        $e = rejection(fn () => validateSplit(splitForm([ln(FOOD, '5.00'), ln(CASH, '', '5.00')]), accountGuid(CHECKING)));
        expect($e['lines'])->toBe('Include a line for '.CHECKING.', the account you are entering this in.');
    });

    it('rejects malformed or duplicated split guids', function () {
        $g = str_repeat('a', 32);
        $e = rejection(fn () => validateSplit(splitForm([ln(FOOD, '5.00', '', '', 'not-a-guid'), ln(CASH, '', '5.00', '', $g), ln(SUPPLIES, '0.00')])));
        expect($e)->toHaveKey('lines.0.guid');
        $e = rejection(fn () => validateSplit(splitForm([ln(FOOD, '5.00', '', '', $g), ln(CASH, '', '5.00', '', $g)])));
        expect($e)->toHaveKey('lines.1.guid');
    });

    it('rejects control characters smuggled into text instead of storing them', function () {
        $v = validateSplit(splitForm([ln(CHECKING, '', '5.00', "line1\nline2\x00"), ln(FOOD, '5.00')], ['payee' => "a\r\nb"]));
        expect($v->description)->toBe('a b')->and($v->lines[0]['memo'])->toBe('line1 line2');
    });
});

describe('book-level rules', function () {
    it('rejects mixing currencies', function () {
        $path = tempCopy(fixturePath());
        $pdo = sqlite($path);
        $pdo->exec("insert into commodities (guid,namespace,mnemonic,fullname,cusip,fraction,quote_flag) values ('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee','CURRENCY','EUR','Euro','',100,0)");
        $pdo->exec("update accounts set commodity_guid='eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee' where name='Cash'");
        useBook($path);
        $e = rejection(fn () => validateSplit(splitForm([ln(CHECKING, '', '10.00'), ln(CASH, '5.00'), ln(FOOD, '5.00')])));
        expect($e)->toHaveKey('lines.1.account')->and($e['lines.1.account'])->toContain('same currency');
    });

    it('rejects stock and fund accounts', function () {
        $path = tempCopy(fixturePath());
        $pdo = sqlite($path);
        $pdo->exec("insert into commodities (guid,namespace,mnemonic,fullname,cusip,fraction,quote_flag) values ('cccccccccccccccccccccccccccccccc','NASDAQ','ABC','ABC Corp','',10000,0)");
        $pdo->exec("update accounts set commodity_guid='cccccccccccccccccccccccccccccccc' where name='Supplies'");
        useBook($path);
        $e = rejection(fn () => validateSplit(splitForm([ln(CHECKING, '', '10.00'), ln(SUPPLIES, '10.00')])));
        expect($e['lines.1.account'])->toContain('held in a currency');
    });

    it('rejects accounts with different decimal precision rather than guessing', function () {
        $path = tempCopy(fixturePath());
        sqlite($path)->exec("update accounts set commodity_scu=1000 where name='Supplies'");
        useBook($path);
        $e = rejection(fn () => validateSplit(splitForm([ln(CHECKING, '', '10.00'), ln(SUPPLIES, '10.00')])));
        expect($e['lines'])->toContain('different decimal precision');
    });

    it('reads amounts at an account precision of 0 or 3 decimal places', function () {
        $path = tempCopy(fixturePath());
        sqlite($path)->exec("update accounts set commodity_scu=1000 where name in ('Supplies','Food','Checking')");
        useBook($path);
        $v = validateSplit(splitForm([ln(CHECKING, '', '10.125'), ln(FOOD, '10.125')]));
        expect($v->denom)->toBe(1000)->and(array_column($v->lines, 'num'))->toBe([-10125, 10125]);
    });
});

// =================================================================== create

describe('createSplit', function () {
    it('stores a three-split transaction laid out exactly like GnuCash lays it out', function () {
        $path = writableBook();
        $guid = sw()->createSplit(accountGuid(CHECKING), splitForm(threeLines(), ['num' => '77']));

        $tx = sqlite($path)->query("select * from transactions where guid='$guid'")->fetch(PDO::FETCH_ASSOC);
        expect($tx)->toMatchArray(['num' => '77', 'description' => 'Big shop', 'post_date' => '2026-03-05 10:59:00']);

        $splits = splitRows($path, $guid);
        expect($splits)->toHaveCount(3);
        expect(array_column($splits, 'value_num'))->each->toBeInt()->and(array_map('intval', array_column($splits, 'value_num')))->toBe([-10000, 4000, 6000]);
        foreach ($splits as $s) {
            expect($s['value_denom'])->toBe(100)->and($s['quantity_denom'])->toBe(100)
                ->and($s['quantity_num'])->toBe($s['value_num'])
                ->and($s['memo'])->toBe('')->and($s['action'])->toBe('')
                ->and($s['reconcile_state'])->toBe('n')->and($s['reconcile_date'])->toBe('1970-01-01 00:00:00')
                ->and($s['lot_guid'])->toBeNull()
                ->and($s['guid'])->toMatch('/^[0-9a-f]{32}$/');
        }
        $slot = sqlite($path)->query("select * from slots where obj_guid='$guid' and name='date-posted'")->fetch(PDO::FETCH_ASSOC);
        expect($slot['gdate_val'])->toBe('20260305')->and($slot['slot_type'])->toBe(10);
    });

    it('stores per-line memos', function () {
        $path = writableBook();
        $guid = sw()->createSplit(accountGuid(CHECKING), splitForm([ln(CHECKING, '', '50.00', 'paid'), ln(FOOD, '30.00', '', 'groceries'), ln(SUPPLIES, '20.00', '', 'bags')]));
        expect(array_column(splitRows($path, $guid), 'memo', 'acct'))->toBe(['Checking' => 'paid', 'Supplies' => 'bags', 'Food' => 'groceries']);
    });

    it('moves every account balance by exactly its line and the book still nets to zero', function () {
        writableBook();
        $before = balancesNow();
        sw()->createSplit(accountGuid(CHECKING), splitForm(threeLines()));
        $after = balancesNow();
        $delta = fn (string $n) => bcsub($after[$n], $before[$n], 2);
        expect($delta(CHECKING))->toBe('-100.00')->and($delta(FOOD))->toBe('60.00')->and($delta(SUPPLIES))->toBe('40.00');
        expect(array_reduce($after, fn ($c, $v) => bcadd($c, $v, 2), '0.00'))->toBe('0.00');
    });

    it('shows up in the register as a split transaction with the right running balance', function () {
        writableBook();
        $svc = app(RegisterService::class);
        $guid = sw()->createSplit(accountGuid(CHECKING), splitForm(threeLines(), ['date' => '2030-01-01']));
        $reg = $svc->forAccount(accountGuid(CHECKING));
        $row = collect($reg->rows)->firstWhere('txGuid', $guid);
        expect($row->isSplit)->toBeTrue()->and($row->category)->toBe(RegisterService::SPLIT_LABEL)->and($row->txSplitCount)->toBe(3)
            ->and($row->quantity->toDecimal(2))->toBe('-100.00')->and($row->running->equals($reg->balance))->toBeTrue();
    });

    it('writes nothing, takes no backup and leaves no lock when the input is rejected', function () {
        $path = writableBook();
        $digest = bookDigest($path);
        expect(fn () => sw()->createSplit(accountGuid(CHECKING), splitForm([ln(CHECKING, '', '100.00'), ln(FOOD, '99.00')])))->toThrow(WriteRejected::class);
        expect(bookDigest($path))->toBe($digest)->and(glob(config('gnucash.backup_dir').'/*'))->toBe([]);
    });

    it('backs up first and releases the lock afterwards', function () {
        $path = writableBook();
        sw()->createSplit(accountGuid(CHECKING), splitForm(threeLines()));
        expect(glob(config('gnucash.backup_dir').'/*.gnucash'))->toHaveCount(1);
        expect((int) sqlite($path)->query('select count(*) from gnclock')->fetchColumn())->toBe(0);
    });

    it('refuses while someone else holds the lock, writing nothing', function () {
        $path = writableBook();
        sqlite($path)->exec("insert into gnclock values ('otherhost', 859)");
        $digest = bookDigest($path);
        expect(fn () => sw()->createSplit(accountGuid(CHECKING), splitForm(threeLines())))->toThrow(BookLocked::class);
        expect(bookDigest($path))->toBe($digest);
    });

    it('refuses when editing is switched off', function () {
        $path = writableBook();
        config(['gnucash.writable' => false]);
        $digest = bookDigest($path);
        expect(fn () => sw()->createSplit(accountGuid(CHECKING), splitForm(threeLines())))->toThrow(WriteRejected::class);
        expect(bookDigest($path))->toBe($digest);
    });

    it('is a single all-or-nothing write: a failure part-way leaves no trace', function () {
        $path = writableBook();
        // A trigger that rejects the third split makes the write fail after two rows are already inserted.
        sqlite($path)->exec("create trigger boom before insert on splits when (select count(*) from splits where tx_guid = new.tx_guid) >= 2 begin select raise(abort, 'boom'); end");
        $digest = bookDigest($path);
        expect(fn () => sw()->createSplit(accountGuid(CHECKING), splitForm(threeLines())))->toThrow(\Illuminate\Database\QueryException::class);
        sqlite($path)->exec('drop trigger boom');
        // Only the lock row may differ (released) – compare without it.
        $rows = fn () => (int) sqlite($path)->query("select count(*) from transactions where description='Big shop'")->fetchColumn();
        expect($rows())->toBe(0)->and((int) sqlite($path)->query('select count(*) from gnclock')->fetchColumn())->toBe(0);
        expect(bookDigest($path))->toBe($digest);
    });
});

// =================================================================== update

describe('updateSplit', function () {
    /** A saved three-line transaction, with extra state on its splits that an edit must not destroy. */
    function savedThree(): array
    {
        $path = writableBook();
        $tx = sw()->createSplit(accountGuid(CHECKING), splitForm(threeLines(), ['payee' => 'Original']));
        $splits = collect(splitRows($path, $tx))->keyBy('acct');
        sqlite($path)->exec("update splits set reconcile_state='c', reconcile_date='2026-03-06 12:00:00', action='REF-1' where guid='{$splits['Food']['guid']}'");
        addSlot($path, $splits['Food']['guid'], 'notes', 'keep me');
        addSlot($path, $splits['Supplies']['guid'], 'notes', 'goes away with its split');

        return [$path, $tx, $splits];
    }

    it('keeps the identity, cleared state, action and slots of splits that survive an edit', function () {
        [$path, $tx, $s] = savedThree();
        $token = sw()->fingerprint($tx);
        $before = bookDigest($path);

        sw()->updateSplit($s['Checking']['guid'], $token, splitForm([
            ln(CHECKING, '', '120.00', 'new memo', $s['Checking']['guid']),
            ln(FOOD, '70.00', '', '', $s['Food']['guid']),
            ln(CASH, '50.00'),   // new line replacing Supplies
        ], ['date' => '2026-03-09', 'payee' => 'Edited', 'num' => '8']));

        $rows = collect(splitRows($path, $tx))->keyBy('acct');
        expect($rows->keys()->sort()->values()->all())->toBe(['Cash', 'Checking', 'Food']);
        // surviving splits are the SAME rows
        expect($rows['Checking']['guid'])->toBe($s['Checking']['guid'])->and($rows['Food']['guid'])->toBe($s['Food']['guid']);
        expect($rows['Food']['reconcile_state'])->toBe('c')->and($rows['Food']['reconcile_date'])->toBe('2026-03-06 12:00:00')->and($rows['Food']['action'])->toBe('REF-1');
        expect(sqlite($path)->query("select string_val from slots where obj_guid='{$s['Food']['guid']}' and name='notes'")->fetchColumn())->toBe('keep me');
        // new amounts/memos stored
        expect((int) $rows['Checking']['value_num'])->toBe(-12000)->and($rows['Checking']['memo'])->toBe('new memo')
            ->and((int) $rows['Food']['value_num'])->toBe(7000)->and((int) $rows['Cash']['value_num'])->toBe(5000);
        // the dropped split and everything hanging off it are gone
        expect((int) sqlite($path)->query("select count(*) from splits where guid='{$s['Supplies']['guid']}'")->fetchColumn())->toBe(0);
        expect((int) sqlite($path)->query("select count(*) from slots where obj_guid='{$s['Supplies']['guid']}'")->fetchColumn())->toBe(0);
        // transaction header and the date-posted slot follow the edit
        $t = sqlite($path)->query("select * from transactions where guid='$tx'")->fetch(PDO::FETCH_ASSOC);
        expect($t)->toMatchArray(['description' => 'Edited', 'num' => '8', 'post_date' => '2026-03-09 10:59:00']);
        expect(sqlite($path)->query("select gdate_val from slots where obj_guid='$tx' and name='date-posted'")->fetchColumn())->toBe('20260309');
        expect(bookDigest($path))->not->toBe($before);
    });

    it('keeps the book balanced after an edit', function () {
        [$path, $tx, $s] = savedThree();
        sw()->updateSplit($s['Checking']['guid'], sw()->fingerprint($tx), splitForm([
            ln(CHECKING, '', '10.00', '', $s['Checking']['guid']), ln(FOOD, '10.00', '', '', $s['Food']['guid']),
        ]));
        expect(array_reduce(balancesNow(), fn ($c, $v) => bcadd($c, $v, 2), '0.00'))->toBe('0.00');
        expect(splitRows($path, $tx))->toHaveCount(2);
    });

    it('can turn a two-split transaction into a split transaction and back', function () {
        $path = writableBook();
        $tx = sw()->create(accountGuid(CHECKING), ['date' => '2026-03-01', 'num' => '', 'payee' => 'Two', 'category' => FOOD, 'memo' => '', 'debit' => '', 'credit' => '30.00']);
        $s = collect(splitRows($path, $tx))->keyBy('acct');

        sw()->updateSplit($s['Checking']['guid'], sw()->fingerprint($tx), splitForm([
            ln(CHECKING, '', '30.00', '', $s['Checking']['guid']), ln(FOOD, '20.00', '', '', $s['Food']['guid']), ln(SUPPLIES, '10.00'),
        ], ['payee' => 'Three']));
        expect(splitRows($path, $tx))->toHaveCount(3);

        $s = collect(splitRows($path, $tx))->keyBy('acct');
        sw()->updateSplit($s['Checking']['guid'], sw()->fingerprint($tx), splitForm([
            ln(CHECKING, '', '30.00', '', $s['Checking']['guid']), ln(FOOD, '30.00', '', '', $s['Food']['guid']),
        ], ['payee' => 'Two again']));
        expect(splitRows($path, $tx))->toHaveCount(2);
        // and the ordinary two-split editor still accepts it
        sw()->update(collect(splitRows($path, $tx))->firstWhere('acct', 'Checking')['guid'], sw()->fingerprint($tx),
            ['date' => '2026-03-01', 'num' => '', 'payee' => 'Plain', 'category' => FOOD, 'memo' => '', 'debit' => '', 'credit' => '31.00']);
    });

    it('rejects a stale form: someone changed the transaction since it was opened', function () {
        [$path, $tx, $s] = savedThree();
        $token = sw()->fingerprint($tx);
        sqlite($path)->exec("update transactions set description='Changed elsewhere' where guid='$tx'");
        $digest = bookDigest($path);
        expect(fn () => sw()->updateSplit($s['Checking']['guid'], $token, splitForm([ln(CHECKING, '', '5.00', '', $s['Checking']['guid']), ln(FOOD, '5.00', '', '', $s['Food']['guid'])])))
            ->toThrow(ConflictDetected::class);
        expect(bookDigest($path))->toBe($digest);
    });

    it('rejects a line that claims a split belonging to a different transaction', function () {
        [$path, $tx, $s] = savedThree();
        $other = sw()->create(accountGuid(CASH), ['date' => '2026-03-02', 'num' => '', 'payee' => 'Elsewhere', 'category' => SALES, 'memo' => '', 'debit' => '9.00', 'credit' => '']);
        $foreign = collect(splitRows($path, $other))->firstWhere('acct', 'Sales')['guid'];
        $digest = bookDigest($path);

        $e = rejection(fn () => sw()->updateSplit($s['Checking']['guid'], sw()->fingerprint($tx), splitForm([
            ln(CHECKING, '', '9.00', '', $s['Checking']['guid']), ln(FOOD, '9.00', '', '', $foreign),
        ])));
        expect($e)->toHaveKey('lines.1.guid');
        expect(bookDigest($path))->toBe($digest);   // the foreign split was not hijacked
    });

    it('rejects an unbalanced edit and changes nothing', function () {
        [$path, $tx, $s] = savedThree();
        $digest = bookDigest($path);
        $e = rejection(fn () => sw()->updateSplit($s['Checking']['guid'], sw()->fingerprint($tx), splitForm([
            ln(CHECKING, '', '100.00', '', $s['Checking']['guid']), ln(FOOD, '60.00', '', '', $s['Food']['guid']),
        ])));
        expect($e['lines'])->toContain('differ by 40.00');
        expect(bookDigest($path))->toBe($digest);
    });

    it('refuses to touch a transaction with a reconciled split', function () {
        [$path, $tx, $s] = savedThree();
        sqlite($path)->exec("update splits set reconcile_state='y' where guid='{$s['Supplies']['guid']}'");
        $digest = bookDigest($path);
        $e = rejection(fn () => sw()->updateSplit($s['Checking']['guid'], sw()->fingerprint($tx), splitForm([
            ln(CHECKING, '', '10.00', '', $s['Checking']['guid']), ln(FOOD, '10.00', '', '', $s['Food']['guid']),
        ])));
        expect($e['_'])->toContain('reconciled');
        expect(bookDigest($path))->toBe($digest);
        expect(sw()->splitEditBlocker($tx))->toContain('reconciled');
    });

    it('refuses a transaction whose value and quantity differ (a different commodity)', function () {
        [$path, $tx, $s] = savedThree();
        sqlite($path)->exec("update splits set quantity_num = quantity_num * 2 where guid='{$s['Food']['guid']}'");
        $e = rejection(fn () => sw()->updateSplit($s['Checking']['guid'], sw()->fingerprint($tx), splitForm([
            ln(CHECKING, '', '10.00', '', $s['Checking']['guid']), ln(FOOD, '10.00', '', '', $s['Food']['guid']),
        ])));
        expect($e['_'])->toContain('different commodities');
        expect(sw()->splitEditBlocker($tx))->toContain('different commodities');
    });

    it('reports a transaction deleted elsewhere as a conflict', function () {
        [$path, $tx, $s] = savedThree();
        $token = sw()->fingerprint($tx);
        sqlite($path)->exec("delete from splits where tx_guid='$tx'; delete from transactions where guid='$tx'");
        expect(fn () => sw()->updateSplit($s['Checking']['guid'], $token, splitForm([ln(CHECKING, '', '1.00'), ln(FOOD, '1.00')])))->toThrow(WriteRejected::class);
    });

    it('lets an edit move a line to a different account', function () {
        [$path, $tx, $s] = savedThree();
        sw()->updateSplit($s['Checking']['guid'], sw()->fingerprint($tx), splitForm([
            ln(CHECKING, '', '100.00', '', $s['Checking']['guid']), ln(FOOD, '60.00', '', '', $s['Food']['guid']), ln(CASH, '40.00', '', '', $s['Supplies']['guid']),
        ]));
        $row = collect(splitRows($path, $tx))->firstWhere('guid', $s['Supplies']['guid']);
        expect($row['acct'])->toBe('Cash')->and((int) $row['value_num'])->toBe(4000);
    });
});

describe('splitEditBlocker', function () {
    it('allows an ordinary split transaction (the fixture’s Costco run)', function () {
        useBook(fixturePath());
        $tx = sqlite(fixturePath())->query("select guid from transactions where description='Costco'")->fetchColumn();
        expect(sw()->splitEditBlocker($tx))->toBeNull();
    });
});
