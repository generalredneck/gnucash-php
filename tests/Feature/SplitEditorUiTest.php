<?php

use App\Livewire\Register;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

const UI_CHK = 'Assets:Current Assets:Checking';
const UI_FOOD = 'Expenses:Food';
const UI_SUP = 'Expenses:Supplies';
const UI_CASH = 'Assets:Current Assets:Cash';

function uiSplit(string $path, string $desc, string $account): array
{
    $pdo = sqlite($path);
    $tx = $pdo->query('select guid from transactions where description='.$pdo->quote($desc))->fetchColumn();
    $split = $pdo->query("select guid from splits where tx_guid='$tx' and account_guid='".accountGuid($account)."'")->fetchColumn();

    return [$tx, $split];
}

function uiLine(string $account, string $debit = '', string $credit = '', string $memo = '', ?string $guid = null): array
{
    return ['guid' => $guid, 'account' => $account, 'memo' => $memo, 'debit' => $debit, 'credit' => $credit];
}

function uiRegister(string $account = UI_CHK)
{
    return Livewire::test(Register::class, ['guid' => accountGuid($account)]);
}

// ------------------------------------------------------------------ availability

it('offers a split button only where a new transaction can be entered', function () {
    writableBook();
    uiRegister()->assertSee('New split transaction');
    uiRegister('Assets')->assertDontSee('New split transaction');           // placeholder account
    useBook(fixturePath());
    config(['gnucash.writable' => false]);
    uiRegister()->assertDontSee('New split transaction');                   // read-only
});

it('refuses to open the split editor while another program holds the lock', function () {
    $path = writableBook();
    sqlite($path)->exec("insert into gnclock values ('otherhost', 859)");
    uiRegister()->call('startNewSplit', '2026-03-01')->assertSet('splitMode', false)->assertSet('editing', null)->assertSee('locked by otherhost');
});

it('does not let the browser switch editor mode by itself', function () {
    writableBook();
    expect(fn () => uiRegister()->set('splitMode', true))->toThrow(CannotUpdateLockedPropertyException::class);
});

// ------------------------------------------------------------------ starting

it('starts a new split transaction with this account’s line in place', function () {
    writableBook();
    uiRegister()->call('startNewSplit', '2026-03-01')
        ->assertSet('editing', 'new')->assertSet('splitMode', true)->assertSet('split.date', '2026-03-01')
        ->assertCount('lines', 2)->assertSet('lines.0.account', UI_CHK)->assertSet('lines.1.account', '')
        ->assertSeeHtml('wire:model="lines.0.account"')->assertSeeHtml('id="category-list"')->assertSeeHtml('id="payee-list"')
        ->assertSee('Debits must equal credits');
});

it('opens an existing split transaction with its lines, amounts and a fingerprint', function () {
    $path = writableBook();
    [, $costco] = uiSplit($path, 'Costco', UI_CHK);
    uiRegister()->call('startEdit', $costco)
        ->assertSet('editing', $costco)->assertSet('splitMode', true)
        ->assertSet('split.date', '2026-01-09')->assertSet('split.payee', 'Costco')
        ->assertCount('lines', 3)
        ->assertSet('lines.0.account', UI_CHK)->assertSet('lines.0.credit', '75.25')->assertSet('lines.0.debit', '')
        ->assertSet('lines.1.account', UI_FOOD)->assertSet('lines.1.debit', '60.00')        // larger debit first
        ->assertSet('lines.2.account', UI_SUP)->assertSet('lines.2.debit', '15.25');
});

it('shows the edit pencil on split rows now', function () {
    $path = writableBook();
    [, $costco] = uiSplit($path, 'Costco', UI_CHK);
    uiRegister()->assertSeeHtml("wire:click=\"startEdit('$costco')\"");
});

it('opens the one-row editor, not the split editor, for an ordinary transaction', function () {
    $path = writableBook();
    [, $dep] = uiSplit($path, 'Deposit cash', UI_CHK);
    uiRegister()->call('startEdit', $dep)->assertSet('splitMode', false)->assertSet('editing', $dep)->assertSee('Split…');
});

// ------------------------------------------------------------------ converting from the one-row editor

it('carries a new one-row entry into the split editor, mirroring the other side', function () {
    writableBook();
    uiRegister()->call('startNew', '2026-03-01')
        ->set('form', ['date' => '2026-03-02', 'num' => '5', 'payee' => 'Shop', 'category' => UI_FOOD, 'memo' => 'bags', 'debit' => '', 'credit' => '40.00'])
        ->call('toSplit')
        ->assertSet('splitMode', true)->assertSet('editing', 'new')
        ->assertSet('split', ['date' => '2026-03-02', 'num' => '5', 'payee' => 'Shop'])
        ->assertSet('lines.0', uiLine(UI_CHK, '', '40.00', 'bags'))
        ->assertSet('lines.1', uiLine(UI_FOOD, '40.00'));
});

it('carries an existing two-split transaction over keeping the identity of both splits', function () {
    $path = writableBook();
    [$tx, $own] = uiSplit($path, 'Deposit cash', UI_CHK);
    $other = sqlite($path)->query("select guid from splits where tx_guid='$tx' and guid != '$own'")->fetchColumn();
    sqlite($path)->exec("update splits set memo='other side memo' where guid='$other'");

    $c = uiRegister()->call('startEdit', $own)->call('toSplit');
    $c->assertSet('splitMode', true)->assertSet('editing', $own)
        ->assertSet('lines.0.guid', $own)->assertSet('lines.1.guid', $other)->assertSet('lines.1.memo', 'other side memo');
});

it('turns a two-split transaction into three and saves it, keeping the original splits', function () {
    $path = writableBook();
    [$tx, $own] = uiSplit($path, 'Deposit cash', UI_CHK);
    $before = sqlite($path)->query("select guid, account_guid from splits where tx_guid='$tx' order by guid")->fetchAll(PDO::FETCH_ASSOC);

    uiRegister()->call('startEdit', $own)->call('toSplit')
        ->set('lines.0.debit', '100.00')->set('lines.0.credit', '')        // viewed account side
        ->set('lines.1.credit', '60.00')->set('lines.1.debit', '')
        ->call('addLine')                                                  // balancing amount arrives pre-filled
        ->assertSet('lines.2.credit', '40.00')
        ->set('lines.2.account', UI_SUP)
        ->call('save')
        ->assertSet('editing', null)->assertSet('splitMode', false)->assertSee('Split transaction updated.');

    $after = sqlite($path)->query("select guid from splits where tx_guid='$tx'")->fetchAll(PDO::FETCH_COLUMN);
    expect($after)->toHaveCount(3)->and(array_intersect(array_column($before, 'guid'), $after))->toHaveCount(2);
});

// ------------------------------------------------------------------ adding, balancing and removing lines

it('pre-fills a new line with the amount that balances', function (array $lines, string $debit, string $credit) {
    writableBook();
    $c = uiRegister()->call('startNewSplit', '2026-03-01')->set('lines', $lines)->call('addLine');
    $n = count($lines);
    $c->assertSet("lines.$n.debit", $debit)->assertSet("lines.$n.credit", $credit)->assertSet("lines.$n.account", '');
})->with([
    'credit side short' => [[uiLine(UI_CHK, '', '100.00'), uiLine(UI_FOOD, '60.00')], '40.00', ''],
    'debit side short' => [[uiLine(UI_CHK, '100.00'), uiLine(UI_FOOD, '', '35.50')], '', '64.50'],
    'already balanced' => [[uiLine(UI_CHK, '', '10.00'), uiLine(UI_FOOD, '10.00')], '', ''],
    'blank amounts' => [[uiLine(UI_CHK), uiLine(UI_FOOD)], '', ''],
]);

it('leaves a new line empty while other amounts are unreadable', function () {
    writableBook();
    uiRegister()->call('startNewSplit', '2026-03-01')
        ->set('lines', [uiLine(UI_CHK, '', '10.x'), uiLine(UI_FOOD, '4.00')])->call('addLine')
        ->assertSet('lines.2.debit', '')->assertSet('lines.2.credit', '');
});

it('balances a chosen line exactly, in either direction', function () {
    writableBook();
    uiRegister()->call('startNewSplit', '2026-03-01')
        ->set('lines', [uiLine(UI_CHK, '', '100.01'), uiLine(UI_FOOD, '60.02'), uiLine(UI_SUP, '1.00')])
        ->call('balanceLine', 2)->assertSet('lines.2.debit', '39.99')->assertSet('lines.2.credit', '')
        ->set('lines.1.debit', '90.00')->call('balanceLine', 2)
        ->assertSet('lines.2.debit', '10.01')->assertSet('lines.2.credit', '');       // 100.01 credit vs 90.00 debit elsewhere: this line must carry 10.01
});

it('balancing flips a line to the credit column when debits are too high', function () {
    writableBook();
    uiRegister()->call('startNewSplit', '2026-03-01')
        ->set('lines', [uiLine(UI_CHK, '50.00'), uiLine(UI_FOOD, '30.00'), uiLine(UI_SUP, '5.00')])
        ->call('balanceLine', 2)->assertSet('lines.2.credit', '80.00')->assertSet('lines.2.debit', '');
});

it('refuses to balance while another line is unreadable', function () {
    writableBook();
    uiRegister()->call('startNewSplit', '2026-03-01')
        ->set('lines', [uiLine(UI_CHK, '', 'abc'), uiLine(UI_FOOD, '30.00')])
        ->call('balanceLine', 1)->assertSet('formErrors.lines', 'Fix the amounts on the other lines first, then balance.')
        ->assertSet('lines.1.debit', '30.00');
});

it('removes a line and renumbers, but never drops below two lines', function () {
    writableBook();
    $c = uiRegister()->call('startNewSplit', '2026-03-01')
        ->set('lines', [uiLine(UI_CHK, '', '30.00'), uiLine(UI_FOOD, '10.00'), uiLine(UI_SUP, '20.00')])
        ->call('removeLine', 1)->assertCount('lines', 2)->assertSet('lines.1.account', UI_SUP);
    $c->call('removeLine', 1)->assertCount('lines', 2)->assertSet('lines.1.account', '')->assertSet('lines.1.debit', '');
});

it('ignores line actions with a bad index or outside the split editor', function () {
    writableBook();
    uiRegister()->call('removeLine', 7)->call('balanceLine', 3)->call('addLine')->assertSet('lines', []);
    uiRegister()->call('startNewSplit', '2026-03-01')->call('removeLine', 99)->call('balanceLine', -1)->assertCount('lines', 2);
});

it('caps the number of lines', function () {
    writableBook();
    $c = uiRegister()->call('startNewSplit', '2026-03-01');
    for ($i = 0; $i < 120; $i++) {
        $c->call('addLine');
    }
    $c->assertCount('lines', \App\Gnucash\Write\SplitTransactionValidator::MAX_LINES);
});

// ------------------------------------------------------------------ saving

it('saves a new three-line transaction and shows it as a split in the register', function () {
    $path = writableBook();
    uiRegister()->call('startNewSplit', '2026-03-05')
        ->set('split.payee', 'Big shop')
        ->set('lines', [uiLine(UI_CHK, '', '100.00', 'card'), uiLine(UI_FOOD, '60.00'), uiLine(UI_SUP, '40.00')])
        ->call('save')
        ->assertSet('editing', null)->assertSet('splitMode', false)->assertSet('lines', [])
        ->assertSee('Split transaction added.')->assertSee('Big shop')->assertSee('Split (3)');

    $tx = sqlite($path)->query("select guid from transactions where description='Big shop'")->fetchColumn();
    expect((int) sqlite($path)->query("select count(*) from splits where tx_guid='$tx'")->fetchColumn())->toBe(3);
});

it('edits an existing split transaction in place', function () {
    $path = writableBook();
    [$tx, $costco] = uiSplit($path, 'Costco', UI_CHK);
    $guids = sqlite($path)->query("select guid from splits where tx_guid='$tx' order by guid")->fetchAll(PDO::FETCH_COLUMN);

    uiRegister()->call('startEdit', $costco)
        ->set('split.payee', 'Costco (edited)')
        ->set('lines.0.credit', '80.00')->set('lines.1.debit', '60.00')->set('lines.2.debit', '20.00')
        ->call('save')->assertSee('Split transaction updated.')->assertSee('Costco (edited)')->assertSet('editing', null);

    expect(sqlite($path)->query("select guid from splits where tx_guid='$tx' order by guid")->fetchAll(PDO::FETCH_COLUMN))->toBe($guids);
    expect((int) sqlite($path)->query("select value_num from splits where guid='$costco'")->fetchColumn())->toBe(-8000);
});

it('keeps the editor open and explains an imbalance, writing nothing', function () {
    $path = writableBook();
    [, $costco] = uiSplit($path, 'Costco', UI_CHK);
    $digest = bookDigest($path);
    uiRegister()->call('startEdit', $costco)->set('lines.1.debit', '61.00')
        ->call('save')
        ->assertSet('editing', $costco)->assertSet('splitMode', true)
        ->assertSet('formErrors.lines', 'Debits 76.25 and credits 75.25 differ by 1.00. They must be equal.')
        ->assertSee('differ by 1.00');
    expect(bookDigest($path))->toBe($digest);
});

it('marks the exact fields that are wrong', function () {
    writableBook();
    $c = uiRegister()->call('startNewSplit', '2026-03-01')
        ->set('lines', [uiLine(UI_CHK, '', '10.00'), uiLine('No such account', '10.00')])
        ->call('save')
        ->assertSet('formErrors', fn ($e) => ($e['lines.1.account'] ?? null) === 'Line 2: No account with that exact name.');
    expect($c->html())->toContain('class="err"');
});

it('reports a transaction changed elsewhere and keeps the editor open', function () {
    $path = writableBook();
    [$tx, $costco] = uiSplit($path, 'Costco', UI_CHK);
    $c = uiRegister()->call('startEdit', $costco);
    sqlite($path)->exec("update transactions set description='changed elsewhere' where guid='$tx'");
    $c->set('lines.1.memo', 'mine')->call('save')->assertSee('changed somewhere else')->assertSet('editing', $costco);
    expect(sqlite($path)->query("select description from transactions where guid='$tx'")->fetchColumn())->toBe('changed elsewhere');
});

it('shows a lock that appears while the editor is open, writing nothing', function () {
    $path = writableBook();
    $c = uiRegister()->call('startNewSplit', '2026-03-05')
        ->set('lines', [uiLine(UI_CHK, '', '5.00'), uiLine(UI_FOOD, '5.00')])->set('split.payee', 'Locked out');
    sqlite($path)->exec("insert into gnclock values ('otherhost', 859)");
    $digest = bookDigest($path);
    $c->call('save')->assertSee('locked by otherhost')->assertSet('editing', 'new');
    expect(bookDigest($path))->toBe($digest);
});

it('cannot be tricked into editing another transaction’s split via a tampered line guid', function () {
    $path = writableBook();
    [, $costco] = uiSplit($path, 'Costco', UI_CHK);
    [, $foreign] = uiSplit($path, 'Deposit cash', UI_CHK);
    $digest = bookDigest($path);
    uiRegister()->call('startEdit', $costco)->set('lines.1.guid', $foreign)->call('save')
        ->assertSet('editing', $costco)->assertSee('does not match a split of the transaction');
    expect(bookDigest($path))->toBe($digest);
});

it('survives nonsense sent in place of strings', function () {
    $path = writableBook();
    $digest = bookDigest($path);
    uiRegister()->call('startNewSplit', '2026-03-01')
        ->set('lines', [['account' => ['x'], 'debit' => ['y'], 'credit' => null, 'memo' => ['z'], 'guid' => ['q']], ['account' => 5, 'debit' => 1.5]])
        ->set('split', ['date' => ['nope'], 'num' => [], 'payee' => ['p']])
        ->call('save')->assertSet('editing', 'new');
    expect(bookDigest($path))->toBe($digest);
});

it('cancel closes the split editor and forgets its lines', function () {
    writableBook();
    uiRegister()->call('startNewSplit', '2026-03-01')->call('cancel')
        ->assertSet('editing', null)->assertSet('splitMode', false)->assertSet('lines', [])->assertSet('split', []);
});

it('renders the live balance tally and the highlighted own line', function () {
    $path = writableBook();
    [, $costco] = uiSplit($path, 'Costco', UI_CHK);
    $html = uiRegister()->call('startEdit', $costco)->html();
    expect($html)->toContain('split-editor')->toContain('Balanced')->toContain('Out of balance by')->toContain('class="mine"')
        ->toContain('aria-label="Debit, line 2"');
});
