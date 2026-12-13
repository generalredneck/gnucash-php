<?php

beforeEach(fn () => useBook(base_path('tests/Fixtures/reports.gnucash')));

/** the <li> of the sidebar tree for an account, by its guid */
function treeItem(string $html, string $guid): string
{
    preg_match('#<li data-guid="'.$guid.'"[^>]*>#', $html, $m);

    return $m[0] ?? '';
}

it('gives every branch of the sidebar a guid, a default state and a toggle, and leaves leaves plain', function () {
    $html = $this->get('/')->getContent();
    $assets = treeItem($html, accountGuid('Assets'));
    expect($assets)->toContain('data-has-children')->toContain('data-open="1"')->not->toContain('data-reveal');          // top level starts open
    $utilities = treeItem($html, accountGuid('Expenses:Utilities'));
    expect($utilities)->toContain('data-has-children')->toContain('data-open="0"');                                       // deeper levels start closed
    $electric = treeItem($html, accountGuid('Expenses:Utilities:Electric'));
    expect($electric)->toContain('data-guid')->not->toContain('data-has-children')->not->toContain('data-open');
    expect($html)->toContain('class="twisty" data-tree-toggle')->toContain('class="tree" data-tree');
});

it('always reveals the path to the account being viewed, whatever was remembered', function () {
    $html = $this->get(route('accounts.show', accountGuid('Expenses:Utilities:Electric')))->getContent();
    foreach (['Expenses', 'Expenses:Utilities'] as $ancestor) {
        expect(treeItem($html, accountGuid($ancestor)))->toContain('data-reveal="1"')->toContain('data-open="1"');
    }
    expect(treeItem($html, accountGuid('Assets')))->not->toContain('data-reveal');
});

it('offers Expand all and Collapse all in the sidebar, hidden until the script can make them work', function () {
    $html = $this->get('/')->getContent();
    expect($html)->toContain('data-tree-all="expand"')->toContain('data-tree-all="collapse"');
    preg_match('#<div class="tree-tools[^>]*>#', $html, $m);
    expect($m[0])->toContain(' hidden');
});

it('loads the remembering scripts, versioned so a changed script is not served from cache, in the right order', function () {
    $html = $this->get('/')->getContent();
    preg_match_all('#<script src="[^"]*/js/([a-z-]+\.js)\?v=(\d+)"#', $html, $m);
    expect($m[1])->toBe(['open-state.js', 'sidebar.js'])->and($m[2][0])->toMatch('/^\d{9,}$/');
    // the tree is parsed before sidebar.js runs: the script comes right after the list it manages
    expect(strpos($html, 'data-tree>'))->toBeLessThan(strpos($html, 'js/sidebar.js'));
});

it('no longer drives the tree with Alpine, so the remembered state cannot fight it', function () {
    $html = $this->get('/')->getContent();
    preg_match('#<ul class="tree" data-tree>.*?</ul>\s*<script#s', $html, $m);
    expect($m[0])->not->toContain('x-data="{ open')->not->toContain('x-show="open"');
});

it('keeps the hidden accounts switch working on the tree', function () {
    $path = tempCopy(base_path('tests/Fixtures/reports.gnucash'));
    useBook($path);
    sqlite($path)->exec("update accounts set hidden = 1 where name = 'Electric'");
    $html = $this->get('/')->getContent();
    expect(treeItem($html, accountGuid('Expenses:Utilities:Electric')))->toContain('x-show="showHidden"');
});

it('loads the remembering script on the statements too, before the script that uses it', function () {
    $html = $this->get(route('reports.income-statement', ['from' => '2025-10-01', 'to' => '2026-06-30']))->getContent();
    expect(strpos($html, 'js/open-state.js'))->toBeLessThan(strpos($html, 'js/statement.js'));
    expect($html)->toContain('data-statement-action="expand"')->toContain('data-statement-action="collapse"');
    $bs = $this->get(route('reports.balance-sheet'))->getContent();
    expect(strpos($bs, 'js/open-state.js'))->toBeLessThan(strpos($bs, 'js/statement.js'))->and($bs)->toContain('data-statement-action="expand"');
});

it('shows the sidebar on the login-free pages only, and never on the login page', function () {
    config(['gnucash.auth.enabled' => true, 'gnucash.auth.password_hash' => Illuminate\Support\Facades\Hash::driver('bcrypt')->make('correct horse battery')]);
    $this->get('/login')->assertOk()->assertDontSee('data-tree')->assertDontSee('open-state.js');
});
