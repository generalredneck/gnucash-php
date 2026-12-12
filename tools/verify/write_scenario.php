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
$aw = app(App\Gnucash\Write\AccountWriter::class);
$pdo = new PDO('sqlite:'.$book);
$ownSplit = fn (string $tx, string $acct) => $pdo->query("select guid from splits where tx_guid='$tx' and account_guid='$acct'")->fetchColumn();
// Receipts: tiny genuine files, uploaded from outside the receipts folder, which lives under the verify dir.
$receiptsDir = dirname($book).'/receipts';
@mkdir($receiptsDir);
config(['gnucash.receipts_path' => $receiptsDir]);
$sample = [
    'png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='),
    'jpg' => base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/yQALCAABAAEBAREA/8wABgAQEAX/2gAIAQEAAD8A0s8g/9k='),
    'pdf' => "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 10 10]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n",
];
$upload = function (string $kind) use ($sample): string {
    $p = tempnam(sys_get_temp_dir(), 'vrf');
    file_put_contents($p, $sample[$kind]);

    return $p;
};
$in = fn (array $o) => array_merge(['num' => '', 'memo' => '', 'debit' => '', 'credit' => ''], $o);
$ln = fn (string $account, string $debit = '', string $credit = '', string $memo = '', ?string $guid = null) => ['guid' => $guid, 'account' => $account, 'memo' => $memo, 'debit' => $debit, 'credit' => $credit];
$splitGuid = fn (string $tx, string $leafName) => $pdo->query("select s.guid from splits s join accounts a on a.guid=s.account_guid where s.tx_guid='$tx' and a.name='$leafName'")->fetchColumn();

/**
 * Imports a small CSV through the real planner + importRows(): every "add" line is categorised from $categories (by
 * description), every "clear" line marks its existing transaction. Returns what the verifier needs to know.
 *
 * @param  array<string,string>  $categories
 * @return array{adds: list<string>, cleared: list<string>, ids: list<string>}
 */
$importCsv = function (string $csv, string $accountGuid, array $categories) use ($w) {
    $plan = app(App\Gnucash\Import\ImportPlanner::class)->plan($csv, App\Gnucash\Import\ImportMapping::fromArray(
        ['roles' => ['date', 'description', 'amount'], 'skipTop' => 1, 'dateFormat' => 'ymd']), $accountGuid);
    $send = [];
    $adds = $cleared = $ids = [];
    foreach ($plan['rows'] as $r) {
        if ($r['action'] === 'skip') {
            continue;
        }
        $r['category'] = $categories[$r['payee']] ?? $r['category'];
        $r['split'] = $r['action'] === 'clear' ? $r['match']['split'] : null;
        $r['action'] === 'add' ? $adds[] = $r['payee'] : $cleared[] = $r['match']['split'];
        $ids[] = $r['id'];
        $send[] = $r;
    }
    $result = $w->importRows($accountGuid, $send);
    // importing the same rows again must change nothing
    $again = $w->importRows($accountGuid, $send);
    if ($again['added'] !== 0 || $again['cleared'] !== 0) {
        throw new RuntimeException('re-import was not idempotent: '.json_encode($again));
    }

    return ['adds' => $adds, 'cleared' => $cleared, 'ids' => $ids, 'result' => $result];
};

/**
 * Reconciles an account through the real ReconcileService + ReconcileWriter: ticks every row (or only the cleared ones) dated on
 * or before $date and finishes with the ending balance that makes the difference zero, typed the way a statement shows it.
 *
 * @return array{account: string, date: string, guids: list<string>}
 */
$reconcile = function (string $accountGuid, string $date, bool $onlyCleared) use ($w) {
    $svc = app(App\Gnucash\Reconcile\ReconcileService::class);
    $data = $svc->load($accountGuid);
    $ticked = array_values(array_filter($data['rows'], fn ($r) => $r['d'] <= $date && (! $onlyCleared || $r['s'] === 'c')));
    $raw = $data['start'] + array_sum(array_column($ticked, 'a'));
    $natural = $data['account']->type->isCreditNatured() ? -$raw : $raw;
    $ending = (new App\Gnucash\Support\Amount($natural, 10 ** $data['scale']))->toDecimal($data['scale']);
    $guids = array_column($ticked, 'g');
    app(App\Gnucash\Write\ReconcileWriter::class)->apply($accountGuid, $data['token'], $date, $ending, $guids, true);

    return ['account' => $accountGuid, 'date' => $date, 'guids' => $guids, 'ending' => $ending];
};

if ($mode === 'fixture') {
    $checking = $byName('Assets:Current Assets:Checking');
    $cash = $byName('Assets:Current Assets:Cash');

    $t1 = $w->create($checking, $in(['date' => '2026-02-03', 'payee' => 'Hardware', 'category' => 'Expenses:Supplies', 'credit' => '25.00']));
    $t2 = $w->create($cash, $in(['date' => '2026-02-04', 'payee' => 'Farmers market', 'category' => 'Income:Sales', 'debit' => '80.00', 'num' => '12', 'memo' => 'booth']));
    $w->update($ownSplit($t1, $checking), $w->fingerprint($t1), $in(['date' => '2026-02-05', 'payee' => 'Hardware', 'category' => 'Expenses:Food', 'credit' => '27.50']));
    $mystery = $pdo->query("select guid from transactions where description='Mystery deposit'")->fetchColumn();
    $w->delete($mystery, $w->fingerprint($mystery));
    $w->setCleared($ownSplit($t2, $cash), true);

    // Split transactions. Hand-computed effect (see verify_writes.py):
    //  t3 "Big shop": Checking -100.00, Food +60.00, Supplies +40.00
    //  "Costco" (existing 3-split): Checking -75.25 -> -90.00, plus a NEW Cash line +14.75; Supplies/Food unchanged
    $t3 = $w->createSplit($checking, ['date' => '2026-02-10', 'num' => '', 'payee' => 'Big shop', 'lines' => [
        $ln('Assets:Current Assets:Checking', '', '100.00', 'card'), $ln('Expenses:Food', '60.00', '', 'groceries'), $ln('Expenses:Supplies', '40.00'),
    ]]);
    $costco = $pdo->query("select guid from transactions where description='Costco'")->fetchColumn();
    $w->updateSplit($splitGuid($costco, 'Checking'), $w->fingerprint($costco), ['date' => '2026-01-09', 'num' => '', 'payee' => 'Costco run', 'lines' => [
        $ln('Assets:Current Assets:Checking', '', '90.00', '', $splitGuid($costco, 'Checking')),
        $ln('Expenses:Food', '60.00', '', '', $splitGuid($costco, 'Food')),
        $ln('Expenses:Supplies', '15.25', '', '', $splitGuid($costco, 'Supplies')),
        $ln('Assets:Current Assets:Cash', '14.75'),
    ]]);

    // Receipts: attach then detach (link gone, file stays); attach then replace; attach to a split transaction.
    $r1 = $w->attachReceipt($t1, $upload('png'));
    $w->detachReceipt($t1);
    $r2a = $w->attachReceipt($t2, $upload('pdf'));
    $r2b = $w->attachReceipt($t2, $upload('png'));
    $r3 = $w->attachReceipt($t3, $upload('jpg'));

    // CSV import. Hand-computed effect: Checking -4.50 +12.25; Food +4.50; Sales -12.25; and the existing
    // "Pay card" Checking split (-42.17, 2026-01-09) is matched by the third line and marked cleared.
    $imp = $importCsv("Date,Description,Amount\n2026-02-20,Imported coffee,-4.50\n2026-02-21,Imported refund,12.25\n2026-01-09,Pay card,-42.17\n",
        $checking, ['Imported coffee' => 'Expenses:Food', 'Imported refund' => 'Income:Sales']);

    // Reconciliation: the credit card (owes 19.00: charges 42.17 + 9.00 + 10.00, payment 42.17) is reconciled in full.
    $rec = $reconcile($byName('Liabilities:Credit Card'), '2026-01-31', false);

    // Accounts, done last so the transactions above were written under the old names. Hand-computed effect:
    //  Vehicles (placeholder) > Tires: +33.00 from Checking;  Assets:Savings (BANK): +200.00 from Checking
    //  Expenses:Food renamed to Dining; "Temp name" (INCOME) renamed to "Final name"; "Old stuff" stays hidden.
    $acct = fn (array $o) => $aw->create(array_merge(['parent' => '', 'type' => 'EXPENSE', 'name' => '', 'code' => '', 'description' => '', 'placeholder' => false, 'hidden' => false], $o));
    $vehicles = $acct(['name' => 'Vehicles', 'placeholder' => true, 'description' => 'Everything on wheels']);
    $tires = $acct(['parent' => $vehicles, 'name' => 'Tires', 'code' => '5100']);
    $savings = $acct(['parent' => $byName('Assets'), 'type' => 'BANK', 'name' => 'Savings', 'description' => 'Emergency fund']);
    $old = $acct(['parent' => $byName('Expenses'), 'name' => 'Old stuff', 'hidden' => true]);
    $tmp = $acct(['name' => 'Temp name', 'type' => 'INCOME']);
    $t5 = $w->create($checking, $in(['date' => '2026-02-12', 'payee' => 'Tire shop', 'category' => 'Vehicles:Tires', 'credit' => '33.00']));
    $t6 = $w->create($checking, $in(['date' => '2026-02-13', 'payee' => 'To savings', 'category' => 'Assets:Savings', 'credit' => '200.00']));
    $food = $byName('Expenses:Food');
    $aw->update($food, $aw->fingerprint($food), ['name' => 'Dining', 'code' => '', 'description' => 'Eating out', 'hidden' => false, 'placeholder' => false]);
    $aw->update($tmp, $aw->fingerprint($tmp), ['name' => 'Final name', 'code' => '9', 'description' => 'renamed', 'hidden' => false, 'placeholder' => false]);

    file_put_contents($out, json_encode(['reconcile' => $rec, 'import' => $imp, 't1' => $t1, 't2' => $t2, 'deleted' => $mystery, 't3' => $t3, 'costco' => $costco,
        'receipts' => ['t1' => $r1, 't2a' => $r2a, 't2b' => $r2b, 't3' => $r3],
        'accounts' => ['vehicles' => $vehicles, 'tires' => $tires, 'savings' => $savings, 'old' => $old, 'final' => $tmp, 'food' => $food]]));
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
    // A split transaction created, then edited into four lines (keeping the first three splits).
    $t4 = $w->createSplit($bank->guid, ['date' => '2026-12-15', 'num' => '', 'payee' => 'Verify split', 'lines' => [
        $ln($bank->fullname, '', '30.00', 'm1'), $ln($exp->fullname, '10.00', '', 'm2'), $ln($exp2->fullname, '20.00'),
    ]]);
    $w->updateSplit($splitGuid($t4, $bank->name), $w->fingerprint($t4), ['date' => '2026-12-16', 'num' => '9', 'payee' => 'Verify split', 'lines' => [
        $ln($bank->fullname, '', '40.00', 'm1', $splitGuid($t4, $bank->name)),
        $ln($exp->fullname, '10.00', '', 'm2', $pdo->query("select s.guid from splits s where s.tx_guid='$t4' and s.account_guid='{$exp->guid}'")->fetchColumn()),
        $ln($exp2->fullname, '20.00', '', '', $pdo->query("select s.guid from splits s where s.tx_guid='$t4' and s.account_guid='{$exp2->guid}'")->fetchColumn()),
        $ln($exp->fullname, '10.00', '', 'extra'),
    ]]);
    $r4 = $w->attachReceipt($t4, $upload('pdf'));
    // CSV import: two new lines, plus one line copied from an existing not-yet-cleared transaction (which must be matched).
    $cand = $pdo->query("select t.description, substr(t.post_date,1,10) d, s.quantity_num n, s.guid g from splits s join transactions t on t.guid=s.tx_guid
        where s.account_guid='{$bank->guid}' and s.reconcile_state='n' and s.quantity_denom=100 and s.quantity_num != 0 and t.description != '' and t.description not like 'Verify%' and t.description not like '%,%' and t.description not like '%\"%'
        and (select count(*) from splits x where x.tx_guid=t.guid)=2 order by t.post_date desc limit 1")->fetch(PDO::FETCH_ASSOC);
    $csv = "Date,Description,Amount\n2026-12-17,Verify import one,-7.77\n2026-12-18,Verify import two,3.33\n";
    if ($cand) {
        $csv .= $cand['d'].','.$cand['description'].','.number_format($cand['n'] / 100, 2, '.', '')."\n";
    }
    $imp = $importCsv($csv, $bank->guid, ['Verify import one' => $exp->fullname, 'Verify import two' => $exp2->fullname]);
    if ($cand && $imp['cleared'] !== [$cand['g']]) {
        throw new RuntimeException('the copied line was not matched to its own transaction: '.json_encode($imp['cleared']));
    }
    // Reconciliation: every cleared split of the bank account up to the end of November 2026.
    $rec = $reconcile($bank->guid, '2026-11-30', true);
    // Accounts: a placeholder group, a child (then edited), and a hidden top-level bank account.
    $g = $aw->create(['parent' => '', 'type' => 'EXPENSE', 'name' => 'Verify group', 'code' => '', 'description' => 'group', 'placeholder' => true, 'hidden' => false]);
    $gc = $aw->create(['parent' => $g, 'type' => 'EXPENSE', 'name' => 'Verify child', 'code' => '', 'description' => '', 'placeholder' => false, 'hidden' => false]);
    $gh = $aw->create(['parent' => '', 'type' => 'BANK', 'name' => 'Verify hidden', 'code' => '', 'description' => '', 'placeholder' => false, 'hidden' => true]);
    $aw->update($gc, $aw->fingerprint($gc), ['name' => 'Verify child 2', 'code' => '42', 'description' => 'edited', 'hidden' => false, 'placeholder' => false]);
    file_put_contents($out, json_encode(['reconcile' => $rec, 'import' => $imp, 'bank' => $bank->guid, 't1' => $t1, 't2' => $t2, 'deleted' => $t3, 't4' => $t4, 'receipt' => $r4, 'accounts' => ['group' => $g, 'child' => $gc, 'hidden' => $gh]]));
}
echo "scenario ok ($mode)\n";
