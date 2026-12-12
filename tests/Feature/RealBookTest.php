<?php

use App\Gnucash\Models\Transaction;
use App\Gnucash\Services\AccountTree;
use App\Gnucash\Services\RegisterService;
use App\Gnucash\Support\Amount;

// Runs only on a developer machine that has a real book at storage/gnucash/book.gnucash
// (git-ignored). Asserts accounting identities and, if tools/crosscheck.py has been run,
// compares against an independent Python computation. Nothing private is hard-coded here.

$book = __DIR__.'/../../storage/gnucash/book.gnucash';
$cross = __DIR__.'/../../storage/gnucash/crosscheck.json';

beforeEach(function () use ($book) {
    if (! is_file($book)) {
        $this->markTestSkipped('No real book at storage/gnucash/book.gnucash');
    }
    useBook($book);
});

function frac(string $f): Amount
{
    [$n, $d] = explode('/', $f);

    return new Amount((int) $n, (int) $d);
}

it('real book: every account balance sums to zero overall', function () {
    $total = array_reduce(app(AccountTree::class)->load(), fn (Amount $c, $n) => $c->add($n->balance), Amount::zero());
    expect($total->isZero())->toBeTrue("grand total was {$total}");
});

it('real book: every register ends on its account balance with the right row count', function () {
    $nodes = app(AccountTree::class)->load();
    $svc = app(RegisterService::class);
    foreach ($nodes as $n) {
        $reg = $svc->forAccount($n->guid, $nodes);
        expect(count($reg->rows))->toBe($n->splitCount, $n->fullname);
        expect($reg->balance->equals($n->balance))->toBeTrue($n->fullname);
    }
});

it('real book: every transaction balances', function () {
    $bad = [];
    foreach (Transaction::with('splits')->get() as $tx) {
        $sum = $tx->splits->reduce(fn (Amount $c, $s) => $c->add($s->value()), Amount::zero());
        if (! $sum->isZero()) {
            $bad[] = $tx->description;
        }
    }
    expect($bad)->toBe([]);
});

it('real book: matches the independent Python cross-check (balances and running series)', function () use ($cross) {
    if (! is_file($cross)) {
        $this->markTestSkipped('Run: python3 tools/crosscheck.py storage/gnucash/book.gnucash storage/gnucash/crosscheck.json');
    }
    $py = json_decode(file_get_contents($cross), true);
    $byGuid = app(AccountTree::class)->load();
    $nodes = collect($byGuid)->keyBy('fullname');
    $svc = app(RegisterService::class);

    expect($nodes->keys()->sort()->values()->all())->toBe(collect($py['accounts'])->keys()->sort()->values()->all());
    expect(Transaction::count())->toBe($py['transactions']);

    foreach ($py['accounts'] as $name => $expected) {
        $node = $nodes[$name];
        expect($node->balance->equals(frac($expected['balance'])))->toBeTrue("{$name}: {$node->balance}");
        expect($node->splitCount)->toBe($expected['count'], $name);

        $reg = $svc->forAccount($node->guid, $byGuid);
        foreach ($reg->rows as $i => $row) {
            [$splitGuid, $running] = $expected['series'][$i];
            expect($row->splitGuid)->toBe($splitGuid, "{$name} row {$i}: ordering differs");
            expect($row->running->equals(frac($running)))->toBeTrue("{$name} row {$i}: running balance differs");
        }
    }
});

it('real book: every account register page renders, and the busiest is fast', function () {
    $nodes = app(AccountTree::class)->load();
    $slowest = 0.0;
    foreach ($nodes as $n) {
        $t = microtime(true);
        $this->get(route('accounts.show', $n->guid))->assertOk();
        $slowest = max($slowest, microtime(true) - $t);
    }
    $this->get('/')->assertOk();
    expect($slowest)->toBeLessThan(2.0, sprintf('slowest register took %.2fs', $slowest));
});

it('real book: reports match the independent Python computation for every year', function () use ($cross) {
    if (! is_file($cross)) {
        $this->markTestSkipped('Run tools/crosscheck.py first');
    }
    $py = json_decode(file_get_contents($cross), true)['reports'] ?? null;
    if ($py === null) {
        $this->markTestSkipped('crosscheck.json predates the report oracle; rerun tools/crosscheck.py');
    }
    $svc = app(\App\Gnucash\Reports\ReportService::class);
    expect($svc->bookRange())->toBe([$py['first'], $py['last']]);

    $net = fn (array $secs) => frac($secs['income'] ?? '0/1')->add(frac($secs['expense'] ?? '0/1'))->negate();

    foreach ($py['as_of'] as $label => $exp) {
        $date = $label === 'latest' ? $py['last'] : $label;

        $tb = $svc->trialBalance($date, showZero: true);
        expect($tb->debits->equals(frac($exp['debits'])))->toBeTrue("TB debits {$label}: {$tb->debits}");
        expect($tb->credits->equals(frac($exp['credits'])))->toBeTrue("TB credits {$label}: {$tb->credits}");
        expect($tb->balanced())->toBeTrue("TB {$label} unbalanced");
        foreach ($tb->rows as $r) {
            $raw = $r['debit'] ?? ($r['credit'] ? $r['credit']->negate() : Amount::zero());   // zero rows have neither
            expect($raw->equals(frac($exp['own'][$r['line']->fullname] ?? '0/1')))->toBeTrue("TB {$label} {$r['line']->fullname}");
        }

        $bs = $svc->balanceSheet($date);
        expect($bs->totalAssets->equals(frac($exp['sections']['asset'] ?? '0/1')))->toBeTrue("assets {$label}");
        expect($bs->liabilities->total->equals(frac($exp['sections']['liability'] ?? '0/1')->negate()))->toBeTrue("liabilities {$label}");
        expect($bs->equity->total->equals(frac($exp['sections']['equity'] ?? '0/1')->negate()))->toBeTrue("equity {$label}");
        expect($bs->netIncome->equals($net($exp['sections'])))->toBeTrue("net income {$label}");
        expect($bs->difference->isZero())->toBeTrue("balance sheet {$label} out by {$bs->difference}");
    }

    foreach ($py['ranges'] as $range => $exp) {
        [$from, $to] = explode('..', $range);
        $is = $svc->incomeStatement($from, $to, showZero: true);
        expect($is->income->total->equals(frac($exp['sections']['income'] ?? '0/1')->negate()))->toBeTrue("income {$range}");
        expect($is->expense->total->equals(frac($exp['sections']['expense'] ?? '0/1')))->toBeTrue("expense {$range}");
        expect($is->net->equals($net($exp['sections'])))->toBeTrue("net {$range}");
    }
});

it('real book: every report and the health page render, and the slowest is fast', function () {
    $slowest = 0.0;
    foreach (['/health', '/reports/income-statement', '/reports/balance-sheet', '/reports/trial-balance',
        '/reports/income-statement?format=csv', '/reports/balance-sheet?format=csv', '/reports/trial-balance?format=csv',
        '/reports/income-statement?zero=1', '/'] as $url) {
        $t = microtime(true);
        $this->get($url)->assertOk();
        $slowest = max($slowest, microtime(true) - $t);
    }
    expect($slowest)->toBeLessThan(3.0, sprintf('slowest report took %.2fs', $slowest));
});
