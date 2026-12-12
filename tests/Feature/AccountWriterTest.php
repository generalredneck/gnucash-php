<?php

use App\Gnucash\Models\Book;
use App\Gnucash\Services\AccountTree;
use App\Gnucash\Services\BalanceCalculator;
use App\Gnucash\Support\AccountType;
use App\Gnucash\Write\AccountValidator;
use App\Gnucash\Write\AccountWriter;
use App\Gnucash\Write\BookLocked;
use App\Gnucash\Write\ConflictDetected;
use App\Gnucash\Write\TransactionWriter;
use App\Gnucash\Write\WriteRejected;
use Illuminate\Database\QueryException;

function acctWriter(): AccountWriter
{
    return app(AccountWriter::class);
}

function acctNew(array $over = []): array
{
    return array_merge(['parent' => '', 'type' => 'EXPENSE', 'name' => 'Gadgets', 'code' => '', 'description' => '', 'placeholder' => false, 'hidden' => false], $over);
}

function acctCheck(array $input): \App\Gnucash\Write\ValidatedAccount
{
    return app(AccountValidator::class)->validateNew($input, app(AccountTree::class)->load());
}

/** The field => message map from a rejection, or [] if it was accepted. */
function acctErrors(array $input): array
{
    try {
        acctCheck($input);

        return [];
    } catch (WriteRejected $e) {
        return $e->errors;
    }
}

function acctRoot(): string
{
    return (string) Book::query()->first()->root_account_guid;
}

function acctRow(string $path, string $guid): array
{
    return sqlite($path)->query("select * from accounts where guid='$guid'")->fetch(PDO::FETCH_ASSOC);
}

function acctSlots(string $path, string $guid): array
{
    return sqlite($path)->query("select name, slot_type, string_val from slots where obj_guid='$guid' order by name")->fetchAll(PDO::FETCH_ASSOC);
}

// ================================================================ validation

it('accepts a plain top-level account, in the book\'s own currency', function () {
    useBook(fixturePath());
    $v = acctCheck(acctNew(['type' => 'bank', 'name' => '  Savings  ']));
    expect($v->name)->toBe('Savings')->and($v->type)->toBe(AccountType::Bank)
        ->and($v->parentGuid)->toBe(acctRoot())->and($v->scu)->toBe(100)->and($v->hidden)->toBeFalse()->and($v->placeholder)->toBeFalse();
    expect($v->commodityGuid)->toBe(sqlite(fixturePath())->query("select guid from commodities where mnemonic='USD'")->fetchColumn());
});

it('lets a child inherit its parent\'s currency', function () {
    useBook(fixturePath());
    $v = acctCheck(acctNew(['parent' => accountGuid('Expenses'), 'name' => 'Auto']));
    expect($v->parentGuid)->toBe(accountGuid('Expenses'));
});

it('checks the name', function (string $name, string $expected) {
    useBook(fixturePath());
    expect(acctErrors(acctNew(['name' => $name]))['name'] ?? null)->toContain($expected);
})->with([
    'empty' => ['', 'Enter a name'],
    'only spaces' => ['    ', 'Enter a name'],
    'only control characters' => ["\t\n\0", 'Enter a name'],
    'colon' => ['Auto:Tires', 'cannot contain a colon'],
    'leading colon' => [':x', 'cannot contain a colon'],
    'too long' => [str_repeat('x', 101), 'too long'],
]);

it('cleans odd characters out of the name but keeps ordinary Unicode', function () {
    useBook(fixturePath());
    expect(acctCheck(acctNew(['name' => "Caf\u{e9} \u{2615}\tbar\n"]))->name)->toBe("Caf\u{e9} \u{2615} bar");
    expect(acctCheck(acctNew(['name' => str_repeat('x', 100)]))->name)->toHaveLength(100);
});

it('refuses a name a sibling already has, ignoring case, but not one used elsewhere', function () {
    useBook(fixturePath());
    expect(acctErrors(acctNew(['parent' => accountGuid('Expenses'), 'name' => 'food']))['name'])->toContain('already has an account named "Food"');
    expect(acctErrors(acctNew(['name' => 'ASSETS', 'type' => 'ASSET']))['name'])->toContain('top-level account named "Assets"');
    expect(acctErrors(acctNew(['parent' => accountGuid('Assets'), 'type' => 'BANK', 'name' => 'Food'])))->toBe([]);   // a different parent
});

it('follows GnuCash\'s rules for which types may sit under which parent', function (string $parent, string $type, bool $allowed) {
    useBook(fixturePath());
    $errors = acctErrors(acctNew(['parent' => $parent === '' ? '' : accountGuid($parent), 'type' => $type, 'name' => 'Probe']));
    expect(isset($errors['type']))->toBe(! $allowed, json_encode($errors));
})->with([
    'bank under assets' => ['Assets', 'BANK', true],
    'cash under a bank-type account' => ['Assets:Current Assets:Checking', 'CASH', true],
    'asset under cash' => ['Assets:Current Assets:Cash', 'ASSET', true],
    'receivable under assets' => ['Assets', 'RECEIVABLE', true],
    'expense under expenses' => ['Expenses', 'EXPENSE', true],
    'income under income' => ['Income', 'INCOME', true],
    'equity under equity' => ['Equity', 'EQUITY', true],
    'credit under liabilities' => ['Liabilities', 'CREDIT', true],
    'payable under a credit card' => ['Liabilities:Credit Card', 'PAYABLE', true],
    'expense under assets' => ['Assets', 'EXPENSE', false],
    'asset under expenses' => ['Expenses', 'ASSET', false],
    'income under expenses' => ['Expenses', 'INCOME', false],
    'liability under assets' => ['Assets', 'LIABILITY', false],
    'bank under liabilities' => ['Liabilities', 'BANK', false],
    'equity under assets' => ['Assets', 'EQUITY', false],
    'expense under income' => ['Income', 'EXPENSE', false],
    'any creatable type at top level: expense' => ['', 'EXPENSE', true],
    'any creatable type at top level: liability' => ['', 'LIABILITY', true],
    'any creatable type at top level: equity' => ['', 'EQUITY', true],
]);

it('refuses types that cannot be created here', function (string $type, string $expected) {
    useBook(fixturePath());
    expect(acctErrors(acctNew(['type' => $type]))['type'])->toContain($expected);
})->with([
    'stock' => ['STOCK', 'cannot be created here'],
    'mutual fund' => ['MUTUAL', 'cannot be created here'],
    'trading' => ['TRADING', 'cannot be created here'],
    'root' => ['ROOT', 'cannot be created here'],
    'nonsense' => ['WIZARD', 'cannot be created here'],
    'empty' => ['', 'Choose an account type'],
]);

it('refuses a parent that is not a real, visible account', function (string $parent) {
    useBook(fixturePath());
    expect(acctErrors(acctNew(['parent' => $parent]))['parent'] ?? null)->toContain('Choose an existing parent');
})->with([
    'unknown guid' => [str_repeat('a', 32)],
    'the root account itself' => ['ROOT'],
    'the template root' => ['TEMPLATE'],
    'junk' => ["'; drop table accounts;--"],
]);

it('treats the root and template-root guids as unknown parents', function () {
    useBook(fixturePath());
    $book = Book::query()->first();
    expect(acctErrors(acctNew(['parent' => $book->root_account_guid]))['parent'])->toContain('Choose an existing parent');
    expect(acctErrors(acctNew(['parent' => $book->root_template_guid]))['parent'])->toContain('Choose an existing parent');
});

it('limits code and description, and reads flags strictly', function () {
    useBook(fixturePath());
    $e = acctErrors(acctNew(['code' => str_repeat('c', 101), 'description' => str_repeat('d', 501)]));
    expect($e)->toHaveKeys(['code', 'description']);
    expect(acctErrors(acctNew(['code' => str_repeat('c', 100), 'description' => str_repeat('d', 500)])))->toBe([]);

    foreach ([true, 1, '1', 'true', 'on', 'yes'] as $on) {
        expect(AccountValidator::flag($on))->toBeTrue();
    }
    foreach ([false, 0, '0', 'false', 'off', '', null, [], ['on'], 'TRUE ', 2] as $off) {
        expect(AccountValidator::flag($off))->toBeFalse();
    }
});

it('survives non-text input without a PHP warning', function () {
    useBook(fixturePath());
    $e = acctErrors(['parent' => ['x'], 'type' => ['EXPENSE'], 'name' => ['y'], 'code' => ['z'], 'description' => new stdClass, 'hidden' => ['1'], 'placeholder' => [1]]);
    expect($e)->toHaveKeys(['type', 'name']);
});

it('reports every problem at once', function () {
    useBook(fixturePath());
    expect(array_keys(acctErrors(['parent' => 'nope', 'type' => '', 'name' => '', 'code' => str_repeat('c', 200)])))
        ->toEqualCanonicalizing(['parent', 'type', 'name', 'code']);
});

// ================================================================ creating

it('creates an account laid out exactly like GnuCash lays out its own', function () {
    $path = writableBook();
    $guid = acctWriter()->create(acctNew(['parent' => accountGuid('Expenses'), 'name' => 'Auto', 'description' => 'Car costs', 'code' => '5100']));

    $row = acctRow($path, $guid);
    expect($row)->toMatchArray([
        'name' => 'Auto', 'account_type' => 'EXPENSE', 'commodity_scu' => 100, 'non_std_scu' => 0,
        'parent_guid' => accountGuid('Expenses'), 'code' => '5100', 'description' => 'Car costs', 'hidden' => 0, 'placeholder' => 0,
    ]);
    expect($row['commodity_guid'])->toBe(sqlite($path)->query("select guid from commodities where mnemonic='USD'")->fetchColumn());
    expect($guid)->toMatch('/^[0-9a-f]{32}$/')->and(acctSlots($path, $guid))->toBe([]);   // a plain account has no slots

    // storage types match a row GnuCash/piecash wrote (NULL vs '' vs int vs text), column by column
    $cols = ['guid', 'name', 'account_type', 'commodity_guid', 'commodity_scu', 'non_std_scu', 'parent_guid', 'code', 'description', 'hidden', 'placeholder'];
    $typeof = fn (string $g) => sqlite($path)->query('select '.implode(',', array_map(fn ($c) => "typeof($c)", $cols))." from accounts where guid='$g'")->fetch(PDO::FETCH_NUM);
    expect($typeof($guid))->toBe($typeof(accountGuid('Expenses:Food')));
});

it('stores empty text as an empty string, never NULL', function () {
    $path = writableBook();
    $guid = acctWriter()->create(acctNew());
    $row = acctRow($path, $guid);
    expect($row['code'])->toBe('')->and($row['description'])->toBe('');
});

it('writes the placeholder and hidden flags as both a column and a slot, like GnuCash', function () {
    $path = writableBook();
    $guid = acctWriter()->create(acctNew(['name' => 'Group', 'placeholder' => true, 'hidden' => true]));
    expect(acctRow($path, $guid))->toMatchArray(['placeholder' => 1, 'hidden' => 1]);
    expect(acctSlots($path, $guid))->toBe([
        ['name' => 'hidden', 'slot_type' => 4, 'string_val' => 'true'],
        ['name' => 'placeholder', 'slot_type' => 4, 'string_val' => 'true'],
    ]);

    // the slot row has the layout of the rows in a real GnuCash 5 book: NULL double/guid/gdate, epoch timestamp, 0/1 numeric
    // (the piecash-made fixture lays its own slots out differently, so it is not the reference here)
    $mine = sqlite($path)->query("select * from slots where obj_guid='$guid' and name='placeholder'")->fetch(PDO::FETCH_ASSOC);
    expect(array_diff_key($mine, ['id' => 1]))->toBe([
        'obj_guid' => $guid, 'name' => 'placeholder', 'slot_type' => 4, 'int64_val' => 0, 'string_val' => 'true', 'double_val' => null,
        'timespec_val' => '1970-01-01 00:00:00', 'guid_val' => null, 'numeric_val_num' => 0, 'numeric_val_denom' => 1, 'gdate_val' => null,
    ]);
});

it('changes nothing in the book except the one new account (and its flag slots)', function () {
    $path = writableBook();
    $before = ['tx' => sqlite($path)->query('select * from transactions order by guid')->fetchAll(PDO::FETCH_ASSOC),
        'splits' => sqlite($path)->query('select * from splits order by guid')->fetchAll(PDO::FETCH_ASSOC),
        'accounts' => (int) sqlite($path)->query('select count(*) from accounts')->fetchColumn(),
        'slots' => (int) sqlite($path)->query('select count(*) from slots')->fetchColumn()];
    acctWriter()->create(acctNew(['name' => 'Group', 'placeholder' => true]));
    expect(sqlite($path)->query('select * from transactions order by guid')->fetchAll(PDO::FETCH_ASSOC))->toBe($before['tx']);
    expect(sqlite($path)->query('select * from splits order by guid')->fetchAll(PDO::FETCH_ASSOC))->toBe($before['splits']);
    expect((int) sqlite($path)->query('select count(*) from accounts')->fetchColumn())->toBe($before['accounts'] + 1);
    expect((int) sqlite($path)->query('select count(*) from slots')->fetchColumn())->toBe($before['slots'] + 1);
});

it('puts the new account in the tree with the right name, depth and place', function () {
    writableBook();
    $parent = acctWriter()->create(acctNew(['parent' => accountGuid('Expenses'), 'name' => 'Auto', 'placeholder' => true]));
    $child = acctWriter()->create(acctNew(['parent' => $parent, 'name' => 'Tires']));
    $nodes = app(AccountTree::class)->load();
    expect($nodes[$child]->fullname)->toBe('Expenses:Auto:Tires')->and($nodes[$child]->depth)->toBe(2)
        ->and($nodes[$child]->parentGuid)->toBe($parent)->and($nodes[$parent]->placeholder)->toBeTrue()
        ->and($nodes[$child]->scale)->toBe(2)->and($nodes[$child]->type)->toBe(AccountType::Expense);
    expect($nodes[$parent]->children)->toHaveCount(1);
});

it('makes an account that transactions can immediately use', function () {
    $path = writableBook();
    acctWriter()->create(acctNew(['parent' => accountGuid('Expenses'), 'name' => 'Auto']));
    $tx = app(TransactionWriter::class)->create(accountGuid('Assets:Current Assets:Checking'), [
        'date' => '2026-03-01', 'num' => '', 'payee' => 'Tire shop', 'category' => 'Expenses:Auto', 'memo' => '', 'debit' => '', 'credit' => '80.00',
    ]);
    expect((int) sqlite($path)->query("select count(*) from splits where tx_guid='$tx'")->fetchColumn())->toBe(2);
    expect(balancesNow()['Expenses:Auto'])->toBe('80.00');
});

it('refuses a placeholder as the category of a transaction, as for any other placeholder', function () {
    writableBook();
    acctWriter()->create(acctNew(['parent' => accountGuid('Expenses'), 'name' => 'Auto', 'placeholder' => true]));
    expect(fn () => app(TransactionWriter::class)->create(accountGuid('Assets:Current Assets:Checking'), [
        'date' => '2026-03-01', 'num' => '', 'payee' => 'x', 'category' => 'Expenses:Auto', 'memo' => '', 'debit' => '', 'credit' => '1.00',
    ]))->toThrow(WriteRejected::class, 'placeholder');
});

it('keeps names with quotes, SQL, Unicode and emoji exactly', function () {
    $path = writableBook();
    $before = (int) sqlite($path)->query('select count(*) from accounts')->fetchColumn();
    $names = ["x'; drop table accounts;--", "Caf\u{e9} \u{1F4B8}", '日本語', 'a"b', 'back\\slash', '%_like'];
    foreach ($names as $name) {
        $guid = acctWriter()->create(acctNew(['name' => $name, 'description' => $name]));
        expect(acctRow($path, $guid)['name'])->toBe($name)->and(acctRow($path, $guid)['description'])->toBe($name);
    }
    expect((int) sqlite($path)->query('select count(*) from accounts')->fetchColumn())->toBe($before + count($names));
});

it('stores a distinct account per call, with distinct guids', function () {
    $path = writableBook();
    $before = (int) sqlite($path)->query('select count(*) from accounts')->fetchColumn();
    $guids = [acctWriter()->create(acctNew(['name' => 'A'])), acctWriter()->create(acctNew(['name' => 'B'])), acctWriter()->create(acctNew(['name' => 'C']))];
    expect(array_unique($guids))->toHaveCount(3)->and((int) sqlite($path)->query('select count(*) from accounts')->fetchColumn())->toBe($before + 3);
});

it('allows the same name under different parents', function () {
    writableBook();
    acctWriter()->create(acctNew(['parent' => accountGuid('Expenses'), 'name' => 'Misc']));
    acctWriter()->create(acctNew(['parent' => accountGuid('Income'), 'type' => 'INCOME', 'name' => 'Misc']));
    expect(collect(app(AccountTree::class)->load())->pluck('fullname')->all())->toContain('Expenses:Misc', 'Income:Misc');
});

// ================================================================ safety of the write

it('backs the book up first and releases the lock afterwards', function () {
    $path = writableBook();
    acctWriter()->create(acctNew());
    expect(glob(config('gnucash.backup_dir').'/*.gnucash'))->toHaveCount(1)
        ->and((int) sqlite($path)->query('select count(*) from gnclock')->fetchColumn())->toBe(0);
});

it('refuses while another program holds the lock, and writes nothing', function () {
    $path = writableBook();
    sqlite($path)->exec("insert into gnclock values ('otherhost', 859)");
    $digest = bookDigest($path);
    expect(fn () => acctWriter()->create(acctNew()))->toThrow(BookLocked::class);
    expect(bookDigest($path))->toBe($digest)->and(glob(config('gnucash.backup_dir').'/*'))->toBe([]);
});

it('refuses when editing is switched off', function () {
    $path = writableBook();
    config(['gnucash.writable' => false]);
    $digest = bookDigest($path);
    expect(fn () => acctWriter()->create(acctNew()))->toThrow(WriteRejected::class, 'turned off');
    expect(acctWriter()->unavailableReason())->toContain('turned off')->and(bookDigest($path))->toBe($digest);
});

it('rolls everything back, and frees the lock, if the write fails part-way', function () {
    $path = writableBook();
    sqlite($path)->exec("create trigger boom before insert on slots when new.name='placeholder' begin select raise(abort,'boom'); end");
    $digest = bookDigest($path);
    expect(fn () => acctWriter()->create(acctNew(['name' => 'Doomed', 'placeholder' => true])))->toThrow(QueryException::class);
    sqlite($path)->exec('drop trigger boom');
    expect(bookDigest($path))->toBe($digest);   // no half-made account left behind, lock row gone too
});

it('catches a same-name account added while the form was open, even though validation passed', function () {
    $path = writableBook();
    $stale = app(AccountTree::class)->load();                     // what the form saw
    acctWriter()->create(acctNew(['name' => 'Rival']));           // someone else adds it
    app()->instance(AccountTree::class, new class(app(BalanceCalculator::class), $stale) extends AccountTree {
        public function __construct(BalanceCalculator $b, private array $fixed) { parent::__construct($b); }

        public function load(?string $asOf = null, ?string $from = null): array { return $this->fixed; }
    });
    $before = (int) sqlite($path)->query('select count(*) from accounts')->fetchColumn();
    expect(fn () => app()->make(AccountWriter::class)->create(acctNew(['name' => 'rival'])))->toThrow(WriteRejected::class, 'already an account named "Rival"');
    expect((int) sqlite($path)->query('select count(*) from accounts')->fetchColumn())->toBe($before);
});

it('says so when the parent was deleted while the form was open', function () {
    $path = writableBook();
    $parent = acctWriter()->create(acctNew(['name' => 'Short-lived', 'placeholder' => true]));
    $stale = app(AccountTree::class)->load();
    sqlite($path)->exec("delete from accounts where guid='$parent'");
    app()->instance(AccountTree::class, new class(app(BalanceCalculator::class), $stale) extends AccountTree {
        public function __construct(BalanceCalculator $b, private array $fixed) { parent::__construct($b); }

        public function load(?string $asOf = null, ?string $from = null): array { return $this->fixed; }
    });
    expect(fn () => app()->make(AccountWriter::class)->create(acctNew(['parent' => $parent, 'name' => 'Orphan-to-be'])))
        ->toThrow(WriteRejected::class, 'no longer exists');
});

it('re-checks the parent under the lock, in case it vanishes between validation and the write', function () {
    $path = writableBook();
    $digest = bookDigest($path);
    app()->instance(AccountValidator::class, new class extends AccountValidator {
        public function validateNew(array $input, array $nodes): \App\Gnucash\Write\ValidatedAccount
        {
            return new \App\Gnucash\Write\ValidatedAccount('Ghost child', AccountType::Expense, str_repeat('d', 32), 'c', 100, '', '', false, false);
        }
    });
    expect(fn () => app()->make(AccountWriter::class)->create(acctNew()))->toThrow(ConflictDetected::class, 'parent account was deleted');
    expect(bookDigest($path))->toBe($digest);
});

// ================================================================ editing

function acctEdit(string $guid, array $over = [], ?string $token = null): void
{
    $row = sqlite(config('database.connections.gnucash_rw.database'))->query("select * from accounts where guid='$guid'")->fetch(PDO::FETCH_ASSOC);
    acctWriter()->update($guid, $token ?? acctWriter()->fingerprint($guid), array_merge([
        'name' => $row['name'], 'code' => $row['code'], 'description' => $row['description'],
        'hidden' => (bool) $row['hidden'], 'placeholder' => (bool) $row['placeholder'],
    ], $over));
}

it('renames an account, and its children and transactions follow', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    $splits = (int) sqlite($path)->query("select count(*) from splits where account_guid='$food'")->fetchColumn();
    $sub = acctWriter()->create(acctNew(['parent' => $food, 'name' => 'Snacks']));

    acctEdit($food, ['name' => 'Groceries']);

    expect(acctRow($path, $food)['name'])->toBe('Groceries');
    $nodes = app(AccountTree::class)->load();
    expect($nodes[$food]->fullname)->toBe('Expenses:Groceries')->and($nodes[$sub]->fullname)->toBe('Expenses:Groceries:Snacks');
    expect((int) sqlite($path)->query("select count(*) from splits where account_guid='$food'")->fetchColumn())->toBe($splits);
    expect(balancesNow())->toHaveKey('Expenses:Groceries')->not->toHaveKey('Expenses:Food');
    // the new name is usable as a category straight away
    app(TransactionWriter::class)->create(accountGuid('Assets:Current Assets:Checking'), [
        'date' => '2026-03-01', 'num' => '', 'payee' => 'x', 'category' => 'Expenses:Groceries', 'memo' => '', 'debit' => '', 'credit' => '1.00',
    ]);
});

it('changes only what was edited, never type, parent or currency', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    $before = acctRow($path, $food);
    acctEdit($food, ['description' => 'Eating', 'code' => '5000']);
    $after = acctRow($path, $food);
    expect(array_diff_assoc($after, $before))->toBe(['code' => '5000', 'description' => 'Eating']);
});

it('keeps type, parent and currency even if the input tries to change them', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    $before = acctRow($path, $food);
    acctWriter()->update($food, acctWriter()->fingerprint($food), ['name' => 'Food', 'type' => 'INCOME', 'parent' => accountGuid('Income'), 'commodity_guid' => 'x', 'code' => '', 'description' => '']);
    $after = acctRow($path, $food);
    expect([$after['account_type'], $after['parent_guid'], $after['commodity_guid']])->toBe([$before['account_type'], $before['parent_guid'], $before['commodity_guid']]);
});

it('hides and unhides, keeping the column and slot in step', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    acctEdit($food, ['hidden' => true]);
    expect(acctRow($path, $food)['hidden'])->toBe(1)->and(acctSlots($path, $food))->toBe([['name' => 'hidden', 'slot_type' => 4, 'string_val' => 'true']]);
    expect(app(AccountTree::class)->load()[$food]->hidden)->toBeTrue();
    acctEdit($food, ['hidden' => false]);
    expect(acctRow($path, $food)['hidden'])->toBe(0)->and(acctSlots($path, $food))->toBe([]);
});

it('turns an empty account into a placeholder and back, keeping the slot in step', function () {
    $path = writableBook();
    $guid = acctWriter()->create(acctNew(['name' => 'Group']));
    acctEdit($guid, ['placeholder' => true]);
    expect(acctRow($path, $guid)['placeholder'])->toBe(1)->and(acctSlots($path, $guid))->toBe([['name' => 'placeholder', 'slot_type' => 4, 'string_val' => 'true']]);
    acctEdit($guid, ['placeholder' => false]);
    expect(acctRow($path, $guid)['placeholder'])->toBe(0)->and(acctSlots($path, $guid))->toBe([]);
});

it('will not make an account that holds transactions a placeholder', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    $digest = bookDigest($path);
    try {
        acctEdit($food, ['placeholder' => true]);
        $this->fail('expected a rejection');
    } catch (WriteRejected $e) {
        expect($e->errors['placeholder'])->toContain('holds 5 transactions');
    }
    expect(bookDigest($path))->toBe($digest);
});

it('catches transactions added after the form opened, before making a placeholder', function () {
    $path = writableBook();
    $guid = acctWriter()->create(acctNew(['name' => 'Group']));
    $stale = app(AccountTree::class)->load();            // looks empty
    app(TransactionWriter::class)->create(accountGuid('Assets:Current Assets:Checking'), [
        'date' => '2026-03-01', 'num' => '', 'payee' => 'x', 'category' => 'Group', 'memo' => '', 'debit' => '', 'credit' => '1.00',
    ]);
    app()->instance(AccountTree::class, new class(app(BalanceCalculator::class), $stale) extends AccountTree {
        public function __construct(BalanceCalculator $b, private array $fixed) { parent::__construct($b); }

        public function load(?string $asOf = null, ?string $from = null): array { return $this->fixed; }
    });
    $w = app()->make(AccountWriter::class);
    // the stale tree says "empty", so validation passes; the check under the lock sees the transaction and refuses
    expect(fn () => $w->update($guid, $w->fingerprint($guid), ['name' => 'Group', 'code' => '', 'description' => '', 'placeholder' => true, 'hidden' => false]))
        ->toThrow(WriteRejected::class, 'cannot be a placeholder');
    expect(acctRow($path, $guid)['placeholder'])->toBe(0);
});

it('rejects a rename onto a sibling, but allows changing only the case of its own name', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    expect(fn () => acctEdit($food, ['name' => 'supplies']))->toThrow(WriteRejected::class, 'already has an account named "Supplies"');
    expect(acctRow($path, $food)['name'])->toBe('Food');
    acctEdit($food, ['name' => 'FOOD']);
    expect(acctRow($path, $food)['name'])->toBe('FOOD');
});

it('refuses a colon or empty name on edit', function () {
    writableBook();
    $food = accountGuid('Expenses:Food');
    expect(fn () => acctEdit($food, ['name' => 'A:B']))->toThrow(WriteRejected::class, 'colon');
    expect(fn () => acctEdit($food, ['name' => '  ']))->toThrow(WriteRejected::class, 'Enter a name');
});

it('detects a change made elsewhere since the form opened, and does not overwrite it', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    $token = acctWriter()->fingerprint($food);
    sqlite($path)->exec("update accounts set description='changed by GnuCash' where guid='$food'");
    expect(fn () => acctEdit($food, ['description' => 'mine'], $token))->toThrow(ConflictDetected::class);
    expect(acctRow($path, $food)['description'])->toBe('changed by GnuCash');
});

it('detects an account added or removed under it as a conflict only when its own row changes', function () {
    writableBook();
    $food = accountGuid('Expenses:Food');
    $token = acctWriter()->fingerprint($food);
    acctWriter()->create(acctNew(['parent' => $food, 'name' => 'Snacks']));      // a child does not change this row
    acctEdit($food, ['description' => 'ok'], $token);
    expect(true)->toBeTrue();
});

it('reports an account deleted while the form was open', function () {
    $path = writableBook();
    $guid = acctWriter()->create(acctNew(['name' => 'Short-lived']));
    $token = acctWriter()->fingerprint($guid);
    sqlite($path)->exec("delete from accounts where guid='$guid'");
    expect(fn () => acctWriter()->update($guid, $token, ['name' => 'Short-lived', 'code' => '', 'description' => 'x']))->toThrow(WriteRejected::class, 'no longer exists');
});

it('will not edit the root or an unknown account', function () {
    writableBook();
    foreach ([acctRoot(), Book::query()->first()->root_template_guid, str_repeat('b', 32)] as $guid) {
        expect(fn () => acctWriter()->update($guid, '', ['name' => 'x', 'code' => '', 'description' => '']))->toThrow(WriteRejected::class, 'no longer exists');
    }
});

it('an edit takes a backup and releases the lock; it is refused under a foreign lock', function () {
    $path = writableBook();
    $food = accountGuid('Expenses:Food');
    acctEdit($food, ['description' => 'a']);
    expect(glob(config('gnucash.backup_dir').'/*.gnucash'))->toHaveCount(1)->and((int) sqlite($path)->query('select count(*) from gnclock')->fetchColumn())->toBe(0);
    sqlite($path)->exec("insert into gnclock values ('otherhost', 1)");
    expect(fn () => acctEdit($food, ['description' => 'b']))->toThrow(BookLocked::class);
    expect(acctRow($path, $food)['description'])->toBe('a');
});
