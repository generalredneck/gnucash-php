<?php

use App\Gnucash\Models\Account;
use App\Gnucash\Services\LockInspector;
use App\Gnucash\Services\SchemaGuard;
use App\Gnucash\Services\SchemaMismatch;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => useBook(fixturePath()));

it('accepts a piecash-generated GnuCash book', function () {
    $result = app(SchemaGuard::class)->assertCompatible();
    expect($result['missing'])->toBe([])
        ->and($result['versions'])->toHaveKey('Gnucash');
});

it('rejects a SQLite file that is not a GnuCash book', function () {
    $path = tempCopy(fixturePath());
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec('drop table splits');
    $pdo = null;
    useBook($path);

    app(SchemaGuard::class)->assertCompatible();
})->throws(SchemaMismatch::class, 'splits');

it('names the missing column when a table is incomplete', function () {
    $path = tempCopy(fixturePath());
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec('alter table splits drop column quantity_denom');
    $pdo = null;
    useBook($path);

    expect(app(SchemaGuard::class)->inspect()['missing'])->toBe(['splits.quantity_denom']);
});

it('opens the book read-only at the driver level', function () {
    expect(fn () => Account::query()->where('name', 'Assets')->update(['name' => 'Hacked']))
        ->toThrow(QueryException::class, 'readonly');
    expect(Account::query()->where('name', 'Assets')->exists())->toBeTrue();
});

it('does not modify the fixture file just by reading it', function () {
    $before = hash_file('sha256', fixturePath());
    Account::query()->count();
    DB::connection('gnucash')->select('select count(*) from splits');
    expect(hash_file('sha256', fixturePath()))->toBe($before);
});

it('reports no lock on a clean book', function () {
    expect(app(LockInspector::class)->isLocked())->toBeFalse();
});

it('detects a GnuCash lock row', function () {
    $path = tempCopy(fixturePath());
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec("insert into gnclock (hostname, pid) values ('desktop', 4242)");
    $pdo = null;
    useBook($path);

    $locks = app(LockInspector::class);
    expect($locks->isLocked())->toBeTrue()
        ->and($locks->holders())->toBe([['hostname' => 'desktop', 'pid' => 4242]]);
});

it('accepts the capitalised gnclock columns that real GnuCash writes', function () {
    $path = tempCopy(fixturePath());
    $pdo = new PDO('sqlite:'.$path);
    $pdo->exec('alter table gnclock rename column hostname to "Hostname"');
    $pdo->exec('alter table gnclock rename column pid to "PID"');
    $pdo->exec("insert into gnclock values ('otherhost', 859)");
    $pdo = null;
    useBook($path);

    expect(app(SchemaGuard::class)->inspect()['missing'])->toBe([]);
    expect(app(LockInspector::class)->holders())->toBe([['hostname' => 'otherhost', 'pid' => 859]]);
});
