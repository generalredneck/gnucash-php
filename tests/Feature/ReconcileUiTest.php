<?php

use App\Livewire\Reconcile;
use Livewire\Livewire;

function recPage(string $account = REC_CHECKING)
{
    return Livewire::test(Reconcile::class, ['guid' => accountGuid($account)]);
}

function recToken($c): string
{
    return $c->instance()->render()->getData()['data']['token'];
}

it('opens the reconcile page for an account, with the labels for its type', function () {
    writableBook();
    $this->get(route('reconcile', accountGuid(REC_CHECKING)))->assertOk()->assertSee('Reconcile '.REC_CHECKING)
        ->assertSee('Statement date')->assertSee('Ending balance')->assertSee('Starting balance')->assertSee('Difference')
        ->assertSee('Deposits')->assertSee('Withdrawals')->assertSee('Finish reconciliation')->assertSee('Save progress')
        ->assertSee('Nothing in this account has been reconciled yet');
    $this->get(route('reconcile', accountGuid(REC_CARD)))->assertOk()->assertSee('Payments')->assertSee('Charges');
});

it('hands the rows, the starting balance and the sign convention to the browser', function () {
    writableBook();
    $html = recPage()->html();
    foreach (['Opening balance', 'Deposit cash', 'Costco', 'Mystery deposit'] as $d) {
        expect($html)->toContain($d);
    }
    $cfg = recPage()->instance()->render()->getData()['config'];
    expect($cfg['start'])->toBe(0)->and($cfg['scale'])->toBe(2)->and($cfg['credit'])->toBeFalse()
        ->and(count($cfg['rows']))->toBe(6)->and(array_keys((array) $cfg['checked']))->toHaveCount(2);         // the two cleared ones start ticked
    expect(recPage(REC_CARD)->instance()->render()->getData()['config']['credit'])->toBeTrue();
});

it('has no page for a placeholder or an account that is not there', function () {
    writableBook();
    $this->get(route('reconcile', accountGuid('Assets')))->assertNotFound();
    $this->get(route('reconcile', str_repeat('0', 32)))->assertNotFound();
    $this->get('/accounts/not-a-guid/reconcile')->assertNotFound();
});

it('finishes: reconciles the ticked splits and returns to the register with a message', function () {
    $path = writableBook();
    $g = recGuids();
    $c = recPage();
    $c->call('apply', recToken($c), '2026-01-31', '1300.00', [$g['Opening balance'], $g['Deposit cash']], true)
        ->assertRedirect(route('accounts.show', accountGuid(REC_CHECKING)));
    expect(session('reconcile_notice'))->toContain('Reconciled 2 transactions')->toContain('2026-01-31')
        ->and(recStates($path)['Deposit cash'][0])->toBe('y');
    $this->get(route('accounts.show', accountGuid(REC_CHECKING)))->assertSee('Reconciled 2 transactions')->assertSee('✓ Reconcile');
});

it('shows why it could not finish, and changes nothing', function () {
    $path = writableBook();
    $digest = bookDigest($path);
    $g = recGuids();
    $c = recPage();
    $c->call('apply', recToken($c), '2026-01-31', '5.00', [$g['Deposit cash']], true)->assertSee('difference is not zero')->assertNoRedirect();
    expect(bookDigest($path))->toBe($digest);
});

it('saves progress and stays on the page with a message', function () {
    $path = writableBook();
    $g = recGuids();
    $c = recPage();
    $c->call('apply', recToken($c), '2026-01-31', '', [$g['Deposit cash'], $g['Costco']], false)->assertRedirect(route('reconcile', accountGuid(REC_CHECKING)));
    expect(session('reconcile_notice'))->toContain('Progress saved')->toContain('1 newly cleared')->toContain('1 no longer cleared')
        ->and(recStates($path)['Costco'][0])->toBe('c');
    $this->get(route('reconcile', accountGuid(REC_CHECKING)))->assertSee('Progress saved');
});

it('tells the user when the page is out of date', function () {
    $path = writableBook();
    $g = recGuids();
    $c = recPage();
    $token = recToken($c);
    sqlite($path)->exec("update splits set reconcile_state = 'c' where guid = '{$g['Refund']}'");
    $c->call('apply', $token, '2026-01-31', '', [$g['Costco']], false)->assertSee('Reload the page');
});

it('ignores tampered arguments', function () {
    $path = writableBook();
    $digest = bookDigest($path);
    $c = recPage();
    $c->call('apply', recToken($c), 'tomorrow', '', [], false)->assertSee('valid statement date');
    $c->call('apply', 'forged-token', '2026-01-31', '', [], false)->assertSee('Reload the page');
    expect(bookDigest($path))->toBe($digest);
});

it('shows the page but disables saving when the book is read-only or locked', function () {
    $path = writableBook();
    config(['gnucash.writable' => false]);
    recPage()->assertSee('Read-only')->assertSee('turned off')->assertSeeHtml('disabled');
    config(['gnucash.writable' => true]);
    sqlite($path)->exec("insert into gnclock values ('otherhost', 7)");
    recPage()->assertSee('locked by otherhost');
});

it('escapes descriptions in the data it gives the browser', function () {
    $path = writableBook();
    sqlite($path)->exec("update transactions set description = '</script><script>alert(1)</script>' where description = 'Refund'");
    $html = recPage()->html();
    expect($html)->not->toContain('</script><script>alert(1)')->and($html)->toContain('alert(1)');
});

it('links to the reconcile page from the register only when it can be used', function () {
    writableBook();
    $this->get(route('accounts.show', accountGuid(REC_CHECKING)))->assertSee('✓ Reconcile');
    $this->get(route('accounts.show', accountGuid('Assets')))->assertDontSee('✓ Reconcile');
    config(['gnucash.writable' => false]);
    $this->get(route('accounts.show', accountGuid(REC_CHECKING)))->assertDontSee('✓ Reconcile');
});
