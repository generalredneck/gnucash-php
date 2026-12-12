<?php

use App\Livewire\Register;
use Livewire\Livewire;

beforeEach(function () {
    useBook(fixturePath());
    config(['gnucash.receipts_path' => sys_get_temp_dir()]);
});

function guidOf(string $fullname): string
{
    return collect(app(\App\Gnucash\Services\AccountTree::class)->load())->first(fn ($n) => $n->fullname === $fullname)->guid;
}

it('renders the register page with payee, category and balances', function () {
    $this->get(route('accounts.show', guidOf('Assets:Current Assets:Checking')))
        ->assertOk()
        ->assertSee('Checking')
        ->assertSee('Deposit cash')
        ->assertSee('Assets:Current Assets:Cash')
        ->assertSee('Deposit')      // bank column heading
        ->assertSee('Withdrawal')
        ->assertSee(\App\Gnucash\Support\Money::format(amt(end(golden()['registers']['Assets:Current Assets:Checking'])['running'])))
        ->assertSee('Split (3)');
});

it('404s for an unknown or malformed account id', function () {
    $this->get('/accounts/'.str_repeat('0', 32))->assertNotFound();
    $this->get('/accounts/not-a-guid')->assertNotFound();
});

it('shows newest first by default and oldest first on request', function () {
    $guid = guidOf('Assets:Current Assets:Checking');
    // Expected order comes from piecash (date, num, entry time), not from this code.
    $oldestFirst = array_column(golden()['registers']['Assets:Current Assets:Checking'], 'description');

    Livewire::test(Register::class, ['guid' => $guid])
        ->assertSeeInOrder(array_reverse($oldestFirst))
        ->set('order', 'asc')
        ->assertSeeInOrder($oldestFirst);
});

it('filters by search text across payee, category and memo', function () {
    $guid = guidOf('Expenses:Food');
    Livewire::test(Register::class, ['guid' => $guid])
        ->assertSee('Groceries')->assertSee('Costco')
        ->set('search', 'weekly')          // memo of Groceries
        ->assertSee('Groceries')->assertDontSee('Costco')
        ->set('search', 'Credit Card')     // category
        ->assertSee('Groceries')->assertDontSee('Costco')
        ->set('search', '42.17')           // amount
        ->assertSee('Groceries')->assertDontSee('Costco')
        ->set('search', 'zzz-nothing')
        ->assertSee('No transactions match these filters');
});

it('filters by date range inclusively', function () {
    $guid = guidOf('Assets:Current Assets:Checking');
    Livewire::test(Register::class, ['guid' => $guid])
        ->set('from', '2026-01-05')->set('to', '2026-01-09')
        ->assertSee('Deposit cash')->assertSee('Costco')
        ->assertDontSee('Opening balance')->assertDontSee('Mystery deposit');
});

it('filters by cleared state', function () {
    $guid = guidOf('Assets:Current Assets:Checking');
    Livewire::test(Register::class, ['guid' => $guid])
        ->set('state', 'c')
        ->assertSee('Opening balance')->assertSee('Deposit cash')->assertDontSee('Costco')
        ->set('state', 'n')
        ->assertSee('Costco')->assertDontSee('Opening balance');
});

it('keeps running balances from the full register while filtering', function () {
    $guid = guidOf('Assets:Current Assets:Checking');
    // "Costco" alone, but its balance must still be the balance after all earlier transactions (1,224.75).
    Livewire::test(Register::class, ['guid' => $guid])->set('search', 'Costco')->assertSee('1,224.75');
});

it('clears filters', function () {
    $guid = guidOf('Expenses:Food');
    Livewire::test(Register::class, ['guid' => $guid])
        ->set('search', 'weekly')->set('state', 'c')->set('from', '2026-01-01')
        ->call('clearFilters')
        ->assertSet('search', '')->assertSet('state', '')->assertSet('from', '')
        ->assertSee('Costco');
});

it('paginates and clamps out-of-range pages', function () {
    // Build a book with 250 transactions in one account.
    $path = tempCopy(fixturePath());
    $pdo = new PDO('sqlite:'.$path);
    $cash = $pdo->query("select guid from accounts where name='Cash'")->fetchColumn();
    $sales = $pdo->query("select guid from accounts where name='Sales'")->fetchColumn();
    $cur = $pdo->query('select currency_guid from transactions limit 1')->fetchColumn();
    $pdo->beginTransaction();
    for ($i = 1; $i <= 250; $i++) {
        $t = sprintf('%032x', $i);
        $pdo->exec("insert into transactions (guid,currency_guid,num,post_date,enter_date,description) values ('$t','$cur','','2027-01-01 10:59:00','2027-01-01 10:59:00','bulk $i')");
        $pdo->exec("insert into splits (guid,tx_guid,account_guid,memo,action,reconcile_state,value_num,value_denom,quantity_num,quantity_denom) values ('a".substr($t, 1)."','$t','$cash','','','n',100,100,100,100)");
        $pdo->exec("insert into splits (guid,tx_guid,account_guid,memo,action,reconcile_state,value_num,value_denom,quantity_num,quantity_denom) values ('b".substr($t, 1)."','$t','$sales','','','n',-100,100,-100,100)");
    }
    $pdo->commit();
    $pdo = null;
    useBook($path);

    Livewire::test(Register::class, ['guid' => $cash])
        ->assertSee('Showing 1–100 of 253')
        ->call('goToPage', 3)->assertSee('Showing 201–253 of 253')
        ->call('goToPage', 99)->assertSee('Showing 201–253 of 253')   // clamped
        ->call('goToPage', -5)->assertSee('Showing 1–100 of 253');
});

it('shows an attachment link when the file exists and a marker when it does not', function () {
    $dir = receiptsDir(['receipt-1.jpg' => 'jpgdata']);
    Livewire::test(Register::class, ['guid' => guidOf('Expenses:Food')])
        ->assertSeeHtml('href="'.route('receipts.show', ['f' => 'receipt-1.jpg']).'"');

    unlink($dir.'/receipt-1.jpg');
    Livewire::test(Register::class, ['guid' => guidOf('Expenses:Food')])
        ->assertSee('⚠')->assertDontSeeHtml('receipts?f=');
});

it('escapes HTML in payees, memos and names', function () {
    $path = tempCopy(fixturePath());
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec("update transactions set description='<script>alert(1)</script>' where description='Refund'");
    $pdo = null;
    useBook($path);

    Livewire::test(Register::class, ['guid' => guidOf('Expenses:Food')])
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
});

it('renders an empty account gracefully', function () {
    Livewire::test(Register::class, ['guid' => guidOf('Assets')])->assertSee('No transactions in this account');
});
