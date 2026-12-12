<?php

use App\Gnucash\Health\CheckResult;
use App\Gnucash\Health\HealthService;

/** A copy of the reports fixture with its one deliberate imbalance removed: a clean book. */
function cleanBook(): PDO
{
    $path = tempCopy(base_path('tests/Fixtures/reports.gnucash'));
    $pdo = sqlite($path);
    $tx = $pdo->query("select guid from transactions where description='Unknown deposit'")->fetchColumn();
    $pdo->exec("delete from slots where obj_guid='$tx'; delete from splits where tx_guid='$tx'; delete from transactions where guid='$tx'");
    useBook($path);
    receiptsDir([]);

    return $pdo;
}

function check(string $code): CheckResult
{
    return collect(app(HealthService::class)->run())->firstWhere('code', $code);
}

function txGuid(PDO $pdo, string $desc, int $nth = 0): string
{
    return $pdo->query('select guid from transactions where description='.$pdo->quote($desc).' order by post_date limit 1 offset '.$nth)->fetchColumn();
}

it('reports nothing wrong on a clean book', function () {
    cleanBook();
    $results = app(HealthService::class)->run();
    $s = HealthService::summarize($results);
    expect($s['errors'])->toBe(0)->and($s['warnings'])->toBe(0);
    foreach ($results as $r) {
        expect($r->total)->toBe(0, "{$r->code} should be clean");
    }
});

it('lists errors before warnings before info, and findings before empty checks', function () {
    $pdo = cleanBook();
    $pdo->exec("update transactions set description='' where guid='".txGuid($pdo, 'Rent')."'");           // info
    $pdo->exec("update splits set value_num = value_num + 1, quantity_num = quantity_num + 1 where tx_guid='".txGuid($pdo, 'Water co')."' and value_num > 0");   // error
    $order = array_map(fn ($r) => $r->severity, app(HealthService::class)->run());
    expect($order)->toBe(collect($order)->sortBy(fn ($s) => ['error' => 0, 'warning' => 1, 'info' => 2][$s])->values()->all());
    expect(app(HealthService::class)->run()[0]->code)->toBe('unbalanced');
});

// ------------------------------------------------------------------ errors

it('flags an unbalanced transaction with the exact discrepancy', function () {
    $pdo = cleanBook();
    $tx = txGuid($pdo, 'Water co');
    $pdo->exec("update splits set value_num = value_num + 1, quantity_num = quantity_num + 1 where tx_guid='$tx' and value_num > 0");
    $r = check('unbalanced');
    expect($r->severity)->toBe('error')->and($r->total)->toBe(1);
    expect($r->findings[0]->title)->toBe('Water co')->and($r->findings[0]->detail)->toContain('0.01')->and($r->findings[0]->accountGuid)->not->toBeNull();
});

it('does not flag a transaction that mixes denominators but balances', function () {
    $pdo = cleanBook();
    $tx = txGuid($pdo, 'Rent');
    // 900.00 expressed as 900000/1000 on one split, -90000/100 on the other: balanced overall.
    $pdo->exec("update splits set value_num = 900000, value_denom = 1000, quantity_num = 900000, quantity_denom = 1000 where tx_guid='$tx' and value_num > 0");
    expect(check('unbalanced')->total)->toBe(0)->and(check('value_quantity')->total)->toBe(0);
});

it('flags transactions that have no splits', function () {
    $pdo = cleanBook();
    $pdo->exec("delete from splits where tx_guid='".txGuid($pdo, 'Grocer')."'");
    $r = check('no_splits');
    expect($r->severity)->toBe('error')->and($r->total)->toBe(1)->and($r->findings[0]->title)->toBe('Grocer');
});

it('flags splits with no transaction or no account', function () {
    $pdo = cleanBook();
    $acct = $pdo->query("select guid from accounts where name='Food'")->fetchColumn();
    $tx = txGuid($pdo, 'Rent');
    $pdo->exec("insert into splits (guid,tx_guid,account_guid,memo,action,reconcile_state,reconcile_date,value_num,value_denom,quantity_num,quantity_denom) values ('f1f1f1f1f1f1f1f1f1f1f1f1f1f1f1f1','missing-tx','$acct','','','n','1970-01-01 00:00:00',500,100,500,100)");
    $pdo->exec("insert into splits (guid,tx_guid,account_guid,memo,action,reconcile_state,reconcile_date,value_num,value_denom,quantity_num,quantity_denom) values ('f2f2f2f2f2f2f2f2f2f2f2f2f2f2f2f2','$tx','missing-acct','','','n','1970-01-01 00:00:00',0,100,0,100)");
    $r = check('orphan_splits');
    expect($r->total)->toBe(2)->and(collect($r->findings)->pluck('title')->all())->toContain('Split with no transaction', 'Rent');
});

// ------------------------------------------------------------------ warnings

it('flags money in Imbalance accounts, and links to the account', function () {
    cleanBook();
    $path = config('database.connections.gnucash.database');
    $pdo = sqlite($path);
    $imb = $pdo->query("select guid from accounts where name='Imbalance-USD'")->fetchColumn();
    $tx = txGuid($pdo, 'Rent');
    $pdo->exec("update splits set account_guid='$imb' where tx_guid='$tx' and value_num > 0");
    $r = check('imbalance');
    expect($r->severity)->toBe('warning')->and($r->total)->toBe(1);
    expect($r->findings[0]->title)->toBe('Rent')->and($r->findings[0]->detail)->toContain('Imbalance-USD')->and($r->findings[0]->detail)->toContain('900.00')
        ->and($r->findings[0]->accountGuid)->toBe($imb);
});

it('the report fixture itself contains its one planted imbalance', function () {
    useBook(base_path('tests/Fixtures/reports.gnucash'));
    $r = check('imbalance');
    expect($r->total)->toBe(1)->and($r->findings[0]->title)->toBe('Unknown deposit')->and($r->findings[0]->detail)->toContain('-33.33');
});

it('flags single-split transactions', function () {
    $pdo = cleanBook();
    $tx = txGuid($pdo, 'Interest');
    $pdo->exec("delete from splits where tx_guid='$tx' and value_num < 0");
    $r = check('single_split');
    expect($r->severity)->toBe('info');   // a lone non-zero split is *also* flagged, as an error, by the unbalanced check
    expect(check('unbalanced')->total)->toBe(1);
    expect($r->total)->toBe(1)->and($r->findings[0]->title)->toBe('Interest')->and($r->findings[0]->detail)->toContain('Savings');
});

it('flags transactions in placeholder accounts', function () {
    $pdo = cleanBook();
    $n = (int) $pdo->query("select count(*) from splits s join accounts a on a.guid=s.account_guid where a.name='Food'")->fetchColumn();
    $pdo->exec("update accounts set placeholder=1 where name='Food'");
    $r = check('placeholder_splits');
    expect($r->total)->toBe($n)->and($n)->toBeGreaterThan(5);
    expect($r->findings[0]->detail)->toContain('Expenses:Food is a placeholder');
});

it('flags a split whose value and quantity disagree in a same-currency account', function () {
    $pdo = cleanBook();
    $tx = txGuid($pdo, 'Power co');
    $pdo->exec("update splits set quantity_num = quantity_num + 5 where tx_guid='$tx' and value_num > 0");
    $r = check('value_quantity');
    expect($r->total)->toBe(1)->and($r->findings[0]->detail)->toContain('Value')->and($r->findings[0]->detail)->toContain('Electric');
});

it('flags attachments whose file is missing, but not ones that exist', function () {
    $pdo = cleanBook();
    $dir = receiptsDir(['present file.pdf' => 'x']);
    $add = fn (string $tx, string $name) => $pdo->exec("insert into slots (obj_guid,name,slot_type,int64_val,string_val,timespec_val,numeric_val_num,numeric_val_denom) values ('$tx','assoc_uri',4,0,".$pdo->quote($name).",'1970-01-01 00:00:00',0,1)");
    $add(txGuid($pdo, 'Rent', 0), 'present%20file.pdf');
    $add(txGuid($pdo, 'Rent', 1), 'gone%20missing.pdf');
    $r = check('missing_receipts');
    expect($r->total)->toBe(1)->and($r->findings[0]->detail)->toContain('gone missing.pdf')->and($r->findings[0]->accountGuid)->not->toBeNull();
});

// ------------------------------------------------------------------ info

it('flags possible duplicates but not different amounts', function () {
    $pdo = cleanBook();
    $tx = txGuid($pdo, 'Rent', 2);
    $pdo->exec("insert into transactions (guid,currency_guid,num,post_date,enter_date,description) select 'dddddddddddddddddddddddddddddddd', currency_guid, num, post_date, enter_date, description from transactions where guid='$tx'");
    $pdo->exec("insert into splits (guid,tx_guid,account_guid,memo,action,reconcile_state,reconcile_date,value_num,value_denom,quantity_num,quantity_denom,lot_guid) select substr(guid,1,24)||'d1d1d1d1', 'dddddddddddddddddddddddddddddddd', account_guid, memo, action, reconcile_state, reconcile_date, value_num, value_denom, quantity_num, quantity_denom, lot_guid from splits where tx_guid='$tx'");
    $r = check('duplicates');
    expect($r->severity)->toBe('info')->and($r->total)->toBe(2);   // one group per account of the 2-split transaction
    expect($r->findings[0]->detail)->toContain('2 ×');
});

it('lists transactions without a payee', function () {
    $pdo = cleanBook();
    $pdo->exec("update transactions set description='' where guid='".txGuid($pdo, 'Grocer', 3)."'");
    $r = check('empty_payee');
    expect($r->total)->toBe(1)->and($r->findings[0]->title)->toBe('(no payee)');
});

// ------------------------------------------------------------------ limits and summary

it('caps displayed findings but reports the true total', function () {
    $pdo = cleanBook();
    $cur = $pdo->query('select currency_guid from transactions limit 1')->fetchColumn();
    $a = $pdo->query("select guid from accounts where name='Checking'")->fetchColumn();
    $b = $pdo->query("select guid from accounts where name='Food'")->fetchColumn();
    $pdo->beginTransaction();
    for ($i = 1; $i <= 130; $i++) {
        $t = sprintf('%032x', $i);
        $pdo->exec("insert into transactions (guid,currency_guid,num,post_date,enter_date,description) values ('$t','$cur','','2027-02-01 10:59:00','2027-02-01 10:59:00','')");
        $pdo->exec("insert into splits (guid,tx_guid,account_guid,memo,action,reconcile_state,reconcile_date,value_num,value_denom,quantity_num,quantity_denom) values ('a".substr($t, 1)."','$t','$a','','','n','1970-01-01 00:00:00',-{$i}00,100,-{$i}00,100)");
        $pdo->exec("insert into splits (guid,tx_guid,account_guid,memo,action,reconcile_state,reconcile_date,value_num,value_denom,quantity_num,quantity_denom) values ('b".substr($t, 1)."','$t','$b','','','n','1970-01-01 00:00:00',{$i}00,100,{$i}00,100)");
    }
    $pdo->commit();
    $r = check('empty_payee');
    expect($r->total)->toBe(130)->and($r->findings)->toHaveCount(HealthService::LIMIT);
});

it('summarises counts by severity', function () {
    $pdo = cleanBook();
    $pdo->exec("update splits set value_num = value_num + 1, quantity_num = quantity_num + 1 where tx_guid='".txGuid($pdo, 'Water co')."' and value_num > 0");
    $pdo->exec("update transactions set description='' where guid='".txGuid($pdo, 'Rent')."'");
    $s = HealthService::summarize(app(HealthService::class)->run());
    expect($s)->toBe(['errors' => 1, 'warnings' => 0, 'info' => 1]);
});
