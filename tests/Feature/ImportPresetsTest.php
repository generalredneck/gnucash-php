<?php

use App\Gnucash\Import\GnucashPresets;
use App\Gnucash\Import\ImportMapping;
use App\Gnucash\Import\PresetStore;
use App\Gnucash\Write\WriteRejected;

it('reads the CSV import settings out of a GnuCash state file and ignores the rest', function () {
    $r = GnucashPresets::read(gcmSample());
    $byName = collect($r['presets'])->keyBy('name');

    expect($byName->keys()->all())->toBe(['Bank Checking', 'Card', 'Euro Bank'])
        ->and(array_keys($r['skipped']))->toBe(['Splits', 'Fixed']);

    $bank = $byName['Bank Checking'];
    expect($bank->delimiter)->toBe("\t")                       // "\t" as GKeyFile escapes it
        ->and($bank->skipTop)->toBe(7)->and($bank->skipBottom)->toBe(2)
        ->and($bank->dateFormat)->toBe('mdy')                  // GnuCash's list: 0 y-m-d, 1 d-m-y, 2 m-d-y
        ->and($bank->decimal)->toBe('.')
        ->and($bank->roles)->toBe(['date', 'description', 'amount', 'none'])
        ->and($bank->accountGuid)->toBe('11111111111111111111111111111111')
        ->and($bank->accountName)->toBe('Assets:Checking');

    $card = $byName['Card'];
    expect($card->delimiter)->toBe(',')->and($card->dateFormat)->toBe('ymd')
        ->and($card->roles)->toBe(['none', 'none', 'date', 'none', 'none', 'description', 'amount_neg', 'none'])
        ->and($r['notes']['Card'][0])->toContain('Void Reason');

    $euro = $byName['Euro Bank'];
    expect($euro->delimiter)->toBe(';')->and($euro->dateFormat)->toBe('dmy')->and($euro->decimal)->toBe(',')
        ->and($euro->roles)->toBe(['date', 'description', 'withdrawal', 'deposit', 'balance', 'id', 'memo', 'num', 'notes', 'category'])
        ->and($euro->accountGuid)->toBeNull();                 // no BaseAccountGuid in that group
});

it('says why a setting could not be brought over', function () {
    $r = GnucashPresets::read(gcmSample());
    expect($r['skipped']['Splits'])->toContain('multi-split')->and($r['skipped']['Fixed'])->toContain('fixed-width');
});

it('survives a hostile or empty state file', function (string $content) {
    $r = GnucashPresets::read($content);
    expect($r['presets'])->toBe([]);
})->with([
    'empty' => [''],
    'no groups' => ["a=b\nc=d"],
    'group without keys' => ["[Import csv,transaction - Ghost]\n"],
    'binary junk' => ["\0\1\2[[[]]]=="],
]);

it('whitelists whatever it is given when building a mapping', function () {
    $m = ImportMapping::fromArray([
        'name' => str_repeat('x', 500), 'delimiter' => ';;', 'skipTop' => '9999', 'skipBottom' => -3, 'dateFormat' => 'nope',
        'decimal' => 'x', 'roles' => ['date', 'bogus', ['array'], 5, 'amount'], 'accountGuid' => '../../etc', 'accountName' => ['x'],
    ]);
    expect(mb_strlen($m->name))->toBe(80)->and($m->delimiter)->toBeNull()->and($m->skipTop)->toBe(1000)->and($m->skipBottom)->toBe(0)
        ->and($m->dateFormat)->toBe('auto')->and($m->decimal)->toBe('.')
        ->and($m->roles)->toBe(['date', 'none', 'none', 'none', 'amount'])
        ->and($m->accountGuid)->toBeNull()->and($m->accountName)->toBeNull();
});

it('reports what stops a mapping from importing', function () {
    expect((new ImportMapping(roles: ['description']))->problems())->toHaveCount(2)
        ->and((new ImportMapping(roles: ['date', 'deposit']))->problems())->toBe([])
        ->and((new ImportMapping(roles: ['date', 'amount_neg']))->problems())->toBe([]);
});

// --- PresetStore -------------------------------------------------------------------------------------------------

function presetDir(): string
{
    $dir = sys_get_temp_dir().'/imp_'.bin2hex(random_bytes(4));
    config(['gnucash.import_dir' => $dir]);
    register_shutdown_function(function () use ($dir) {
        array_map('unlink', glob($dir.'/*') ?: []);
        @rmdir($dir);
    });

    return $dir;
}

it('saves, lists, remembers and deletes settings', function () {
    $dir = presetDir();
    $store = new PresetStore;
    expect($store->all())->toBe([]);

    $m = ImportMapping::fromArray(['name' => 'My bank', 'roles' => ['date', 'description', 'amount'], 'skipTop' => 1, 'accountGuid' => str_repeat('a', 32)]);
    $store->put($m);
    $store->put(ImportMapping::fromArray(['name' => 'Another', 'roles' => ['date', 'amount']]));

    expect(array_keys($store->all()))->toBe(['Another', 'My bank'])
        ->and($store->get('My bank')->roles)->toBe(['date', 'description', 'amount'])
        ->and(is_file($dir.'/presets.json'))->toBeTrue()
        ->and(glob($dir.'/*.tmp'))->toBe([]);

    // the one preset tied to an account is used for it; "last used" overrides
    expect($store->forAccount(str_repeat('a', 32))->name)->toBe('My bank')
        ->and($store->forAccount(str_repeat('b', 32)))->toBeNull();
    $store->remember(str_repeat('b', 32), 'Another');
    expect($store->forAccount(str_repeat('b', 32))->name)->toBe('Another');

    $store->delete('Another');
    expect($store->get('Another'))->toBeNull()->and($store->forAccount(str_repeat('b', 32)))->toBeNull();
});

it('replaces a setting saved under the same name and refuses a nameless one', function () {
    presetDir();
    $store = new PresetStore;
    $store->put(ImportMapping::fromArray(['name' => 'X', 'skipTop' => 1, 'roles' => ['date']]));
    $store->put(ImportMapping::fromArray(['name' => 'X', 'skipTop' => 3, 'roles' => ['date']]));
    expect($store->all())->toHaveCount(1)->and($store->get('X')->skipTop)->toBe(3);
    expect(fn () => $store->put(ImportMapping::fromArray(['name' => '  '])))->toThrow(WriteRejected::class, 'name');
});

it('is not broken by a damaged or hand-edited settings file', function () {
    $dir = presetDir();
    mkdir($dir, 0775, true);
    file_put_contents($dir.'/presets.json', '{not json');
    expect((new PresetStore)->all())->toBe([]);

    file_put_contents($dir.'/presets.json', json_encode(['presets' => ['ok' => ['roles' => ['date', 'zzz'], 'skipTop' => 'many'], 'bad' => 'string', 5 => []], 'lastUsed' => ['g' => 'missing']]));
    $all = (new PresetStore)->all();
    expect(array_keys($all))->toBe(['ok'])->and($all['ok']->roles)->toBe(['date', 'none'])->and($all['ok']->skipTop)->toBe(0);
});

it('imports the settings from a GnuCash state file and says what it skipped', function () {
    presetDir();
    $store = new PresetStore;
    $r = $store->importGnucash(gcmSample());
    expect($r['imported'])->toBe(['Bank Checking', 'Card', 'Euro Bank'])->and(array_keys($r['skipped']))->toBe(['Splits', 'Fixed'])
        ->and(array_keys($store->all()))->toBe(['Bank Checking', 'Card', 'Euro Bank']);
    // importing again replaces rather than duplicates
    $store->importGnucash(gcmSample());
    expect($store->all())->toHaveCount(3);
});

it('refuses a file that holds no CSV settings, or is far too large', function () {
    presetDir();
    $store = new PresetStore;
    expect(fn () => $store->importGnucash("[Window State]\nwidth=1\n"))->toThrow(WriteRejected::class, 'No saved CSV import settings')
        ->and(fn () => $store->importGnucash(str_repeat('x', GnucashPresets::MAX_BYTES + 1)))->toThrow(WriteRejected::class, 'too large');
});
