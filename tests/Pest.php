<?php

use App\Gnucash\Support\Amount;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

/** Point the "gnucash" connection at a file and drop any cached connection. */
function useBook(string $path): void
{
    config([
        'database.connections.gnucash.database' => $path,
        'database.connections.gnucash_rw.database' => $path,
    ]);
    DB::purge('gnucash');
    DB::purge('gnucash_rw');
}

/** The synthetic piecash-generated fixture (read-only; never modified by tests). */
function fixturePath(): string
{
    return base_path('tests/Fixtures/small.gnucash');
}

/** @return array<string, mixed> what piecash computed for the fixture */
function golden(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/small.golden.json')), true, flags: JSON_THROW_ON_ERROR);
}

/** A throwaway writable copy of a book, deleted automatically at the end of the process. */
function tempCopy(string $source): string
{
    $dst = tempnam(sys_get_temp_dir(), 'gnc').'.gnucash';
    copy($source, $dst);
    register_shutdown_function(fn () => @unlink($dst));

    return $dst;
}

function amt(string $decimal): Amount
{
    return Amount::fromDecimal($decimal);
}

function receiptsDir(array $files = ['receipt-1.jpg' => 'x']): string
{
    $dir = sys_get_temp_dir().'/rcpt_'.bin2hex(random_bytes(4));
    mkdir($dir);
    foreach ($files as $name => $body) {
        file_put_contents($dir.'/'.$name, $body);
    }
    register_shutdown_function(function () use ($dir) {
        array_map('unlink', glob($dir.'/{,.}*', GLOB_BRACE | GLOB_NOSORT) ?: []);
        @rmdir($dir);
    });
    config(['gnucash.receipts_path' => $dir]);

    return $dir;
}


/** A writable temp copy of the fixture, with its own backup directory. Returns the book path. */
function writableBook(): string
{
    $path = tempCopy(fixturePath());
    $backups = sys_get_temp_dir().'/bk_'.bin2hex(random_bytes(4));
    register_shutdown_function(function () use ($backups) {
        array_map('unlink', glob($backups.'/*') ?: []);
        @rmdir($backups);
    });
    useBook($path);
    config(['gnucash.writable' => true, 'gnucash.backup_dir' => $backups, 'gnucash.backup_min_interval_minutes' => 10, 'gnucash.backup_keep' => 40]);

    return $path;
}

/** Order-independent digest of every row in the tables we write, to prove "nothing changed". */
function bookDigest(string $path): string
{
    $pdo = new PDO('sqlite:'.$path);
    $out = [];
    foreach (['transactions', 'splits', 'slots', 'accounts', 'gnclock'] as $t) {
        $rows = $pdo->query("select * from $t")->fetchAll(PDO::FETCH_ASSOC);
        $rows = array_map(fn ($r) => json_encode($r), $rows);
        sort($rows);
        $out[$t] = $rows;
    }

    return sha1(json_encode($out));
}

function accountGuid(string $fullname): string
{
    return collect(app(\App\Gnucash\Services\AccountTree::class)->load())->first(fn ($n) => $n->fullname === $fullname)->guid;
}

/** @return array<string,string> raw balances keyed by account full name, as decimal strings */
function balancesNow(): array
{
    $out = [];
    foreach (app(\App\Gnucash\Services\AccountTree::class)->load() as $n) {
        $out[$n->fullname] = $n->balance->toDecimal(2);
    }

    return $out;
}

function sqlite(string $path): PDO
{
    $pdo = new PDO('sqlite:'.$path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

// ---- CSV import test helpers (shared by the Import*Test files) ----

use App\Gnucash\Import\ImportMapping;
use App\Gnucash\Import\ImportPlanner;

const IMP_CHECKING = 'Assets:Current Assets:Checking';

function impMapping(array $over = []): ImportMapping
{
    return ImportMapping::fromArray($over + ['roles' => ['date', 'description', 'amount'], 'skipTop' => 1, 'dateFormat' => 'ymd']);
}

function impPlan(string $csv, ?ImportMapping $m = null, string $account = IMP_CHECKING): array
{
    return app(ImportPlanner::class)->plan($csv, $m ?? impMapping(), accountGuid($account));
}

/** @return array<string,array<string,mixed>> plan rows keyed by their description (descriptions in these tests are unique) */
function impByPayee(array $plan): array
{
    return collect($plan['rows'])->keyBy('payee')->all();
}

const IMP_CSV = <<<'CSV'
Date,Description,Amount
2026-01-05,DEPOSIT CASH,300.00
2026-01-10,PAY CARD ONLINE,-42.17
2026-01-20,COSTCO WHOLESALE,-75.25
2026-01-21,New Vendor,-10.00
2026-01-21,New Vendor,-10.00
2026-01-22,Weird,abc
2026-01-23,No amount here,
,Total,
2026-01-12,Something else,19.99
CSV;

/** A GnuCash per-book state file, as GnuCash writes it (synthetic: no real accounts or ids). */
function gcmSample(): string
{
    return <<<'GCM'
[Window State]
width=1200
height=800

[Import csv,transaction - Bank Checking]
Name=Bank Checking
SkipStartLines=7
SkipEndLines=2
SkipAltLines=false
CsvFormat=true
Separators=\t
DateFormat=2
CurrencyFormat=0
Encoding=UTF-8
MultiSplit=false
BaseAccountGuid=11111111111111111111111111111111
BaseAccount=Assets:Checking
ColumnTypes=Date;Description;Amount;None;

[Import csv,transaction - Card]
Name=Card
SkipStartLines=4
SkipEndLines=0
SkipAltLines=false
CsvFormat=true
Separators=,
DateFormat=0
CurrencyFormat=0
Encoding=UTF-8
MultiSplit=false
BaseAccountGuid=22222222222222222222222222222222
BaseAccount=Liabilities:Card
ColumnTypes=None;None;Date;None;None;Description;Amount (Negated);Void Reason;

[Import csv,transaction - Euro Bank]
Name=Euro Bank
SkipStartLines=1
CsvFormat=true
Separators=;
DateFormat=1
CurrencyFormat=2
Encoding=windows-1252
MultiSplit=false
ColumnTypes=Date;Description;Withdrawal;Deposit;Balance;Transaction ID;Memo;Number;Notes;Transfer Account

[Import csv,transaction - Splits]
Name=Splits
CsvFormat=true
MultiSplit=true
ColumnTypes=Date;Description

[Import csv,transaction - Fixed]
Name=Fixed
CsvFormat=false
ColumnTypes=Date

[Register 11111111111111111111111111111111]
date_width=120

[dialogs/import/generic_matcher/account_matcher]
foo=bar
GCM;
}
