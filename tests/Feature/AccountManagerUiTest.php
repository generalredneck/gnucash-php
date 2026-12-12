<?php

use App\Gnucash\Services\AccountTree;
use App\Livewire\AccountManager;
use App\Livewire\Register;
use Livewire\Livewire;

function amUi(array $query = [])
{
    return Livewire::withQueryParams($query)->test(AccountManager::class);
}

function amTypes($component): array
{
    return array_map(fn ($t) => $t->value, $component->instance()->allowedTypes($component->instance()->render()->getData()['parentNode']));
}

it('lists every account with its type, flags and transaction count', function () {
    writableBook();
    amUi()->assertOk()
        ->assertSee('Accounts')->assertSee('Checking')->assertSee('Food')->assertSee('Credit card')
        ->assertSee('placeholder')->assertSeeHtml('wire:click="startNew(\'\')"');
    // the page itself is served too, with the nav link
    $this->get(route('accounts.manage'))->assertOk()->assertSee('Imbalance-USD')->assertSeeHtml(route('accounts.manage'));
});

it('shows no add or edit controls, and says why, when the book is read-only', function () {
    writableBook();
    config(['gnucash.writable' => false]);
    amUi()->assertSee('Read-only')->assertSee('turned off')->assertDontSee('＋ New account')->assertDontSee('✎ Edit');
});

it('shows no controls while another program holds the lock', function () {
    $path = writableBook();
    sqlite($path)->exec("insert into gnclock values ('otherhost', 7)");
    amUi()->assertSee('locked by otherhost')->assertDontSee('＋ New account');
});

it('refuses to open the form when editing is unavailable', function () {
    writableBook();
    config(['gnucash.writable' => false]);
    amUi()->call('startNew', '')->assertSet('mode', null)->assertSee('turned off')
        ->call('startEdit', accountGuid('Expenses:Food'))->assertSet('mode', null);
});

it('opens an empty form for a new top-level account', function () {
    writableBook();
    amUi()->call('startNew', '')->assertSet('mode', 'new')->assertSet('form.parent', '')->assertSet('form.type', '')
        ->assertSee('New account')->assertSee('Create account')->assertSeeHtml('aria-label="Account name"');
});

it('opens with the parent filled in from the link on a register or the list', function () {
    writableBook();
    $expenses = accountGuid('Expenses');
    amUi(['new' => $expenses])->assertSet('mode', 'new')->assertSet('form.parent', $expenses)->assertSet('form.type', 'EXPENSE');
    amUi(['new' => '1'])->assertSet('mode', 'new')->assertSet('form.parent', '');                  // junk parent = top level
    amUi(['new' => 'zzz'])->assertSet('mode', 'new')->assertSet('form.parent', '');
});

it('opens for editing from ?edit=, and ignores a bad guid', function () {
    writableBook();
    $food = accountGuid('Expenses:Food');
    amUi(['edit' => $food])->assertSet('mode', 'edit')->assertSet('guid', $food)->assertSet('form.name', 'Food')->assertSee('Edit Expenses:Food');
    amUi(['edit' => str_repeat('a', 32)])->assertSet('mode', null)->assertSee('no longer exists');
    amUi(['edit' => "'; drop table accounts;--"])->assertSet('mode', null)->assertOk();
    amUi(['edit' => ['x']])->assertOk();
});

it('narrows the type menu to what GnuCash allows under the chosen parent', function () {
    writableBook();
    $c = amUi()->call('startNew', '');
    expect(amTypes($c))->toBe(['ASSET', 'BANK', 'CASH', 'RECEIVABLE', 'CREDIT', 'LIABILITY', 'PAYABLE', 'EQUITY', 'INCOME', 'EXPENSE']);

    $c->set('form.parent', accountGuid('Expenses'));
    expect(amTypes($c))->toBe(['EXPENSE']);
    $c->assertSet('form.type', 'EXPENSE');                                                        // defaults to the parent's type

    $c->set('form.parent', accountGuid('Liabilities'));
    expect(amTypes($c))->toBe(['CREDIT', 'LIABILITY', 'PAYABLE']);
    $c->assertSet('form.type', 'LIABILITY');

    $c->set('form.parent', accountGuid('Assets'));
    expect(amTypes($c))->toBe(['ASSET', 'BANK', 'CASH', 'RECEIVABLE'])->and($c->get('form.type'))->toBe('ASSET');

    $c->set('form.type', 'BANK')->set('form.parent', '');                                          // BANK stays valid at the top
    $c->assertSet('form.type', 'BANK');
    $c->set('form.parent', accountGuid('Income'));                                                 // BANK is not valid under income
    $c->assertSet('form.type', 'INCOME');
});

it('creates an account, redirects to the list with a notice, and the account exists', function () {
    $path = writableBook();
    $c = amUi()->call('startNew', accountGuid('Expenses'))
        ->set('form.name', 'Auto')->set('form.description', 'Car costs')->set('form.placeholder', true)
        ->call('save');
    $c->assertRedirect(route('accounts.manage'));
    expect(session('account_notice'))->toBe('Account created: Expenses:Auto.');
    $row = sqlite($path)->query("select * from accounts where name='Auto'")->fetch(PDO::FETCH_ASSOC);
    expect($row)->toMatchArray(['account_type' => 'EXPENSE', 'description' => 'Car costs', 'placeholder' => 1, 'hidden' => 0, 'parent_guid' => accountGuid('Expenses')]);
    // and the page afterwards lists it, under its parent
    $this->withSession(['account_notice' => 'Account created: Expenses:Auto.'])->get(route('accounts.manage'))->assertSee('Account created: Expenses:Auto.')->assertSee('Auto');
});

it('shows each problem next to its field and writes nothing', function () {
    $path = writableBook();
    $digest = bookDigest($path);
    $c = amUi()->call('startNew', '')->set('form.name', 'A:B')->set('form.type', '')->call('save');
    $c->assertSet('formErrors.name', "An account name cannot contain a colon (:); it is what separates a parent from its child.")
        ->assertSet('formErrors.type', 'Choose an account type.')
        ->assertSee('cannot contain a colon')->assertSee('Choose an account type.')->assertNoRedirect()->assertSet('mode', 'new');
    expect(bookDigest($path))->toBe($digest);

    // fixing the form and saving again works, in the same open form
    $c->set('form.name', 'Savings')->set('form.type', 'BANK')->call('save')->assertRedirect(route('accounts.manage'));
});

it('reports a duplicate sibling name', function () {
    writableBook();
    amUi()->call('startNew', accountGuid('Expenses'))->set('form.name', 'food')->call('save')
        ->assertSet('formErrors.name', '"Expenses" already has an account named "Food".')->assertSee('already has an account named');
});

it('edits an account and reports it', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    amUi()->call('startEdit', $food)->set('form.name', 'Groceries')->set('form.hidden', true)->call('save')->assertRedirect(route('accounts.manage'));
    expect(session('account_notice'))->toBe('Account updated: Expenses:Groceries.');
    expect(sqlite($path)->query("select name, hidden from accounts where guid='$food'")->fetch(PDO::FETCH_NUM))->toBe(['Groceries', 1]);
});

it('does not offer to change type, parent or currency when editing', function () {
    writableBook();
    amUi()->call('startEdit', accountGuid('Expenses:Food'))
        ->assertDontSeeHtml('aria-label="Parent account"')->assertDontSeeHtml('aria-label="Account type"')
        ->assertSee('can only be changed in GnuCash')->assertSee('5 transactions');
});

it('blocks making an account with transactions a placeholder, both in the form and on the server', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    $c = amUi()->call('startEdit', $food)->assertSeeHtml('aria-label="Placeholder"');
    expect($c->html())->toMatch('/aria-label="Placeholder"[^>]*disabled|disabled[^>]*aria-label="Placeholder"/');
    $c->set('form.placeholder', true)->call('save')->assertSet('formErrors.placeholder', fn ($m) => str_contains($m, 'holds 5 transactions'))->assertNoRedirect();
    expect(sqlite($path)->query("select placeholder from accounts where guid='$food'")->fetchColumn())->toBe(0);
});

it('tells you when the account was changed elsewhere while the form was open', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    $c = amUi()->call('startEdit', $food)->set('form.description', 'mine');
    sqlite($path)->exec("update accounts set description='theirs' where guid='$food'");
    $c->call('save')->assertSet('failure', fn ($m) => str_contains((string) $m, 'changed somewhere else'))->assertSee('changed somewhere else')->assertNoRedirect();
    expect(sqlite($path)->query("select description from accounts where guid='$food'")->fetchColumn())->toBe('theirs');
});

it('reports a lock taken after the form opened, as a message', function () {
    $path = writableBook();
    $c = amUi()->call('startNew', '')->set('form.name', 'X')->set('form.type', 'BANK');
    sqlite($path)->exec("insert into gnclock values ('otherhost', 7)");
    $c->call('save')->assertSee('locked by otherhost')->assertNoRedirect();
    expect((int) sqlite($path)->query("select count(*) from accounts where name='X'")->fetchColumn())->toBe(0);
});

it('turns an unexpected failure into a plain message and logs it', function () {
    $path = writableBook();
    sqlite($path)->exec("create trigger boom before insert on accounts begin select raise(abort,'boom'); end");
    $c = amUi()->call('startNew', '')->set('form.name', 'X')->set('form.type', 'BANK')->call('save');
    $c->assertSet('failure', 'Could not save the account; nothing was changed. See storage/logs for details.')->assertSee('nothing was changed');
});

it('cancels cleanly', function () {
    $path = writableBook();
    $digest = bookDigest($path);
    amUi()->call('startNew', '')->set('form.name', 'Draft')->call('cancel')->assertSet('mode', null)->assertSet('form', [])->assertDontSee('Create account');
    expect(bookDigest($path))->toBe($digest);
});

it('cannot be driven into edit mode, or onto another account, from the browser', function () {
    writableBook();
    $c = amUi();
    expect(fn () => $c->set('mode', 'edit'))->toThrow(\Exception::class, 'Cannot update locked property');
    $c->call('startEdit', accountGuid('Expenses:Food'));
    expect(fn () => $c->set('guid', accountGuid('Income:Sales')))->toThrow(\Exception::class, 'Cannot update locked property');
    expect(fn () => $c->set('token', 'x'))->toThrow(\Exception::class, 'Cannot update locked property');
});

it('will not edit the root account or a made-up guid through the public method', function () {
    writableBook();
    $root = (string) \App\Gnucash\Models\Book::query()->first()->root_account_guid;
    amUi()->call('startEdit', $root)->assertSet('mode', null)->assertSee('no longer exists');
    amUi()->call('startEdit', 'not-a-guid')->assertSet('mode', null);
});

it('copes with form values of the wrong shape', function () {
    writableBook();
    amUi()->call('startNew', '')->set('form.name', ['x'])->set('form.code', ['y'])->set('form.hidden', ['z'])->call('save')
        ->assertSet('formErrors.name', 'Enter a name for the account.')->assertNoRedirect();
});

it('escapes hostile account names everywhere they are shown', function () {
    $path = writableBook();
    $evil = '<script>alert(1)</script><img src=x onerror=alert(2)>';
    $guid = app(\App\Gnucash\Write\AccountWriter::class)->create(['parent' => '', 'type' => 'EXPENSE', 'name' => $evil, 'code' => '', 'description' => $evil]);
    $html = amUi(['edit' => $guid])->html();
    expect($html)->not->toContain('<script>alert(1)')->not->toContain('<img src=x')->toContain('&lt;script&gt;alert(1)');
    $this->get(route('accounts.manage'))->assertDontSee($evil, false)->assertSee(e($evil), false);
    $this->get(route('accounts.show', $guid))->assertDontSee($evil, false);
});

it('links to the manager from a register: edit this account, add a sub-account', function () {
    writableBook();
    $food = accountGuid('Expenses:Food');
    Livewire::test(Register::class, ['guid' => $food])
        ->assertSeeHtml(route('accounts.manage', ['edit' => $food]))->assertSeeHtml(route('accounts.manage', ['new' => $food]))->assertSee('✎ Account');
    config(['gnucash.writable' => false]);
    Livewire::test(Register::class, ['guid' => $food])->assertDontSee('✎ Account');
});

it('ties the new account into the rest of the app straight away: sidebar, register, categories', function () {
    writableBook();
    app(\App\Gnucash\Write\AccountWriter::class)->create(['parent' => accountGuid('Expenses'), 'type' => 'EXPENSE', 'name' => 'Auto', 'code' => '', 'description' => '']);
    $guid = accountGuid('Expenses:Auto');
    $this->get(route('accounts.show', $guid))->assertOk()->assertSee('Auto');
    $this->get(route('overview'))->assertOk()->assertSee('Expenses:Auto');
    expect(app(AccountTree::class)->load())->toHaveKey($guid);
    // it appears in the category suggestions of another account's register
    Livewire::test(Register::class, ['guid' => accountGuid('Assets:Current Assets:Checking')])->call('startNew', '2026-03-01')->assertSeeHtml('Expenses:Auto');
});
