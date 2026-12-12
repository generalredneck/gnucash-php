<?php

use App\Gnucash\Write\TransactionWriter;
use App\Livewire\Register;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

function editForm(array $over = []): array
{
    return array_merge(['date' => '2026-02-01', 'num' => '', 'payee' => 'UI payee', 'category' => 'Expenses:Food', 'memo' => '', 'debit' => '', 'credit' => '9.99'], $over);
}

function rowGuid(string $path, string $desc, string $account): array
{
    $pdo = sqlite($path);
    $tx = $pdo->query('select guid from transactions where description='.$pdo->quote($desc))->fetchColumn();
    $split = $pdo->query("select guid from splits where tx_guid='$tx' and account_guid='".accountGuid($account)."'")->fetchColumn();

    return [$tx, $split];
}

const CHK = 'Assets:Current Assets:Checking';

it('offers editing controls on a writable book', function () {
    writableBook();
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->assertSee('New transaction')->assertSeeHtml('title="Edit"')->assertSeeHtml('title="Delete"')->assertSeeHtml('cleared-btn');
});

it('hides every editing control when the book is read-only', function () {
    useBook(fixturePath());   // writable=false in the test environment
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->assertDontSee('New transaction')->assertDontSeeHtml('title="Edit"')->assertDontSeeHtml('title="Delete"')->assertDontSeeHtml('cleared-btn')
        ->assertSee('Read-only');
});

it('hides editing and explains why when GnuCash holds the lock', function () {
    $path = writableBook();
    sqlite($path)->exec("insert into gnclock values ('otherhost', 859)");
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->assertDontSee('New transaction')->assertSee('locked by otherhost pid 859');
});

it('does not offer a new-transaction button on placeholder accounts', function () {
    writableBook();
    Livewire::test(Register::class, ['guid' => accountGuid('Assets')])->assertDontSee('New transaction');
});

it('adds a transaction through the form', function () {
    $path = writableBook();
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('startNew', '2026-02-01')
        ->assertSet('editing', 'new')->assertSet('form.date', '2026-02-01')
        ->assertSeeHtml('id="payee-list"')->assertSeeHtml('id="category-list"')
        ->set('form', editForm())
        ->call('save')
        ->assertSet('editing', null)->assertSee('Transaction added.')->assertSee('UI payee')->assertSee('9.99');

    expect((int) sqlite($path)->query("select count(*) from transactions where description='UI payee'")->fetchColumn())->toBe(1);
});

it('falls back to a valid date when the browser sends junk for today', function () {
    writableBook();
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('startNew', "'; drop table x; --")
        ->assertSet('form.date', gmdate('Y-m-d'));
});

it('keeps the form open and shows field errors when validation fails, writing nothing', function () {
    $path = writableBook();
    $digest = bookDigest($path);
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('startNew', '2026-02-01')
        ->set('form', editForm(['credit' => '0', 'category' => 'Expenses:Nope']))
        ->call('save')
        ->assertSet('editing', 'new')
        ->assertSee('No account with that exact name.')->assertSee('Amount cannot be zero.')
        ->assertSeeHtml('class="err"');
    expect(bookDigest($path))->toBe($digest);
});

it('pre-fills the form when editing and saves changes', function () {
    $path = writableBook();
    [$tx, $split] = rowGuid($path, 'Deposit cash', CHK);
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('startEdit', $split)
        ->assertSet('editing', $split)
        ->assertSet('form.payee', 'Deposit cash')->assertSet('form.category', 'Assets:Current Assets:Cash')
        ->assertSet('form.debit', '300.00')->assertSet('form.credit', '')->assertSet('form.date', '2026-01-05')
        ->set('form.payee', 'Deposit cash (edited)')->set('form.debit', '310.00')
        ->call('save')
        ->assertSee('Transaction updated.')->assertSee('Deposit cash (edited)');
    expect(sqlite($path)->query("select description from transactions where guid='$tx'")->fetchColumn())->toBe('Deposit cash (edited)');
    expect((int) sqlite($path)->query("select value_num from splits where guid='$split'")->fetchColumn())->toBe(31000);
});

it('opens a split transaction in the split editor, and still refuses reconciled ones', function () {
    $path = writableBook();
    [, $costco] = rowGuid($path, 'Costco', CHK);
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('startEdit', $costco)->assertSet('editing', $costco)->assertSet('splitMode', true)->assertCount('lines', 3);

    [, $y] = rowGuid($path, 'Deposit cash', CHK);
    sqlite($path)->exec("update splits set reconcile_state='y' where guid='$y'");
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('startEdit', $y)->assertSet('editing', null)->assertSee('only be changed in GnuCash');

    // a reconciled split anywhere in a split transaction blocks the split editor too
    sqlite($path)->exec("update splits set reconcile_state='y' where guid in (select s.guid from splits s join transactions t on t.guid=s.tx_guid where t.description='Costco' and s.value_num = 1525)");
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('startEdit', $costco)->assertSet('editing', null)->assertSet('splitMode', false)->assertSee('reconciled split');
});

it('detects that GnuCash changed the transaction while the editor was open', function () {
    $path = writableBook();
    [$tx, $split] = rowGuid($path, 'Deposit cash', CHK);
    $c = Livewire::test(Register::class, ['guid' => accountGuid(CHK)])->call('startEdit', $split);
    sqlite($path)->exec("update transactions set description='changed elsewhere' where guid='$tx'");
    $c->set('form.memo', 'mine')->call('save')
        ->assertSee('changed somewhere else')->assertSet('editing', $split);
    expect(sqlite($path)->query("select description from transactions where guid='$tx'")->fetchColumn())->toBe('changed elsewhere');
});

it('shows a lock that appears mid-edit and writes nothing', function () {
    $path = writableBook();
    $c = Livewire::test(Register::class, ['guid' => accountGuid(CHK)])->call('startNew', '2026-02-01')->set('form', editForm());
    sqlite($path)->exec("insert into gnclock values ('desktop', 77)");
    $digest = bookDigest($path);
    $c->call('save')->assertSee('locked by desktop pid 77');
    expect(bookDigest($path))->toBe($digest);
});

it('deletes a transaction with its fingerprint, and refuses a stale one', function () {
    $path = writableBook();
    [$tx] = rowGuid($path, 'Deposit cash', CHK);
    $token = app(TransactionWriter::class)->fingerprint($tx);

    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('delete', $tx, 'stale-token')->assertSee('changed somewhere else');
    expect((int) sqlite($path)->query("select count(*) from transactions where guid='$tx'")->fetchColumn())->toBe(1);

    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('delete', $tx, $token)->assertSee('Transaction deleted.')->assertDontSee('Deposit cash');
    expect((int) sqlite($path)->query("select count(*) from transactions where guid='$tx'")->fetchColumn())->toBe(0);
});

it('toggles the cleared state from the register', function () {
    $path = writableBook();
    [, $split] = rowGuid($path, 'Costco', CHK);
    $state = fn () => sqlite($path)->query("select reconcile_state from splits where guid='$split'")->fetchColumn();
    $c = Livewire::test(Register::class, ['guid' => accountGuid(CHK)]);
    $c->call('toggleCleared', $split, 'n');
    expect($state())->toBe('c');
    $c->call('toggleCleared', $split, 'c');
    expect($state())->toBe('n');
});

it('refuses every write action when editing is unavailable, even if called directly', function () {
    $path = writableBook();
    [$tx, $split] = rowGuid($path, 'Deposit cash', CHK);
    sqlite($path)->exec("insert into gnclock values ('desktop', 1)");
    $digest = bookDigest($path);

    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('startNew', '2026-02-01')->assertSet('editing', null)->assertSee('locked by desktop pid 1')
        ->call('startEdit', $split)->assertSet('editing', null)
        ->call('toggleCleared', $split, 'n')->assertSee('locked by desktop')
        ->call('delete', $tx, 'whatever')->assertSee('locked by desktop');
    expect(bookDigest($path))->toBe($digest);
});

it('suggests category and amount from the last use of a payee', function () {
    writableBook();
    Livewire::test(Register::class, ['guid' => accountGuid('Expenses:Food')])
        ->call('startNew', '2026-02-01')
        ->set('form.payee', 'Groceries')->call('suggest')
        ->assertSet('form.category', 'Liabilities:Credit Card')->assertSet('form.debit', '42.17')->assertSet('form.memo', 'weekly');
});

it('does not overwrite what the user already typed when suggesting', function () {
    writableBook();
    Livewire::test(Register::class, ['guid' => accountGuid('Expenses:Food')])
        ->call('startNew', '2026-02-01')
        ->set('form.payee', 'Groceries')->set('form.category', 'Expenses:Supplies')->set('form.credit', '5.00')
        ->call('suggest')->assertSet('form.category', 'Expenses:Supplies')->assertSet('form.credit', '5.00')->assertSet('form.debit', '');
});

it('ignores unknown payees when suggesting', function () {
    writableBook();
    Livewire::test(Register::class, ['guid' => accountGuid('Expenses:Food')])
        ->call('startNew', '2026-02-01')->set('form.payee', 'Nobody Ever')->call('suggest')->assertSet('form.category', '');
});

it('cancels cleanly', function () {
    writableBook();
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('startNew', '2026-02-01')->set('form.payee', 'x')->call('cancel')->assertSet('editing', null)->assertSet('form', []);
});

it('does not let the browser tamper with which record is being edited', function () {
    writableBook();
    $c = Livewire::test(Register::class, ['guid' => accountGuid(CHK)]);
    foreach (['editing', 'token', 'guid'] as $prop) {
        expect(fn () => $c->set($prop, 'x'))->toThrow(CannotUpdateLockedPropertyException::class);
    }
});

it('escapes hostile text in the editor', function () {
    $path = writableBook();
    [$tx, $split] = rowGuid($path, 'Deposit cash', CHK);
    sqlite($path)->exec("update transactions set description='\"><script>alert(1)</script>' where guid='$tx'");
    Livewire::test(Register::class, ['guid' => accountGuid(CHK)])
        ->call('startEdit', $split)
        ->assertDontSeeHtml('<script>alert(1)</script>');
});
