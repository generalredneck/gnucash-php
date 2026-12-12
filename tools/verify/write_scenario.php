<?php
/**
 * Runs a fixed write scenario against a COPY of a book using the real TransactionWriter.
 *   php tools/verify/write_scenario.php <book-copy> <mode: fixture|real> <out.json>
 * Refuses to run on anything that is not under storage/gnucash/verify/.
 */
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[$_, $book, $mode, $out] = $argv;
$book = realpath($book) ?: $book;
if (! str_starts_with($book, realpath('storage/gnucash/verify').'/')) {
    fwrite(STDERR, "Refusing: book must live under storage/gnucash/verify/\n");
    exit(2);
}

config([
    'database.connections.gnucash.database' => $book,
    'database.connections.gnucash_rw.database' => $book,
    'gnucash.writable' => true,
    'gnucash.backup_dir' => dirname($book).'/backups',
]);
DB::purge('gnucash');
DB::purge('gnucash_rw');

$nodes = app(App\Gnucash\Services\AccountTree::class)->load();
$byName = fn (string $n) => collect($nodes)->first(fn ($x) => $x->fullname === $n)?->guid ?? throw new RuntimeException("no account $n");
$w = app(App\Gnucash\Write\TransactionWriter::class);
$pdo = new PDO('sqlite:'.$book);
$ownSplit = fn (string $tx, string $acct) => $pdo->query("select guid from splits where tx_guid='$tx' and account_guid='$acct'")->fetchColumn();
$in = fn (array $o) => array_merge(['num' => '', 'memo' => '', 'debit' => '', 'credit' => ''], $o);

if ($mode === 'fixture') {
    $checking = $byName('Assets:Current Assets:Checking');
    $cash = $byName('Assets:Current Assets:Cash');

    $t1 = $w->create($checking, $in(['date' => '2026-02-03', 'payee' => 'Hardware', 'category' => 'Expenses:Supplies', 'credit' => '25.00']));
    $t2 = $w->create($cash, $in(['date' => '2026-02-04', 'payee' => 'Farmers market', 'category' => 'Income:Sales', 'debit' => '80.00', 'num' => '12', 'memo' => 'booth']));
    $w->update($ownSplit($t1, $checking), $w->fingerprint($t1), $in(['date' => '2026-02-05', 'payee' => 'Hardware', 'category' => 'Expenses:Food', 'credit' => '27.50']));
    $mystery = $pdo->query("select guid from transactions where description='Mystery deposit'")->fetchColumn();
    $w->delete($mystery, $w->fingerprint($mystery));
    $w->setCleared($ownSplit($t2, $cash), true);
    file_put_contents($out, json_encode(['t1' => $t1, 't2' => $t2, 'deleted' => $mystery]));
} else {
    // Real-book copy: pick a busy bank account and any ordinary expense account.
    $bank = collect($nodes)->filter(fn ($n) => $n->type->value === 'BANK' && ! $n->placeholder && $n->splitCount > 0)->sortByDesc('splitCount')->first();
    $exp = collect($nodes)->first(fn ($n) => $n->type->value === 'EXPENSE' && ! $n->placeholder && $n->scale === 2);
    $exp2 = collect($nodes)->first(fn ($n) => $n->type->value === 'EXPENSE' && ! $n->placeholder && $n->scale === 2 && $n->guid !== $exp->guid);
    $t1 = $w->create($bank->guid, $in(['date' => '2026-12-12', 'payee' => 'Verify one', 'category' => $exp->fullname, 'credit' => '25.00', 'memo' => 'm']));
    $t2 = $w->create($bank->guid, $in(['date' => '2026-12-12', 'payee' => 'Verify two', 'category' => $exp->fullname, 'debit' => '80.10', 'num' => '12']));
    $w->update($ownSplit($t1, $bank->guid), $w->fingerprint($t1), $in(['date' => '2026-12-13', 'payee' => 'Verify one', 'category' => $exp2->fullname, 'credit' => '27.50']));
    $w->setCleared($ownSplit($t2, $bank->guid), true);
    $t3 = $w->create($bank->guid, $in(['date' => '2026-12-14', 'payee' => 'Verify three', 'category' => $exp->fullname, 'credit' => '1.00']));
    $w->delete($t3, $w->fingerprint($t3));
    file_put_contents($out, json_encode(['t1' => $t1, 't2' => $t2, 'deleted' => $t3]));
}
echo "scenario ok ($mode)\n";
