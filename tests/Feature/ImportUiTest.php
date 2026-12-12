<?php

use App\Gnucash\Import\ImportFiles;
use App\Gnucash\Import\PresetStore;
use App\Livewire\ImportWizard;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

/** A temp-file-backed upload (UploadedFile::fake() deletes its file when the object is released). */
function impUpload(string $bytes, string $name = 'bank.csv'): UploadedFile
{
    $p = tempnam(sys_get_temp_dir(), 'impu');
    file_put_contents($p, $bytes);
    register_shutdown_function(fn () => @unlink($p));

    return new UploadedFile($p, $name, null, UPLOAD_ERR_OK, true);
}

function impDir(): string
{
    $dir = sys_get_temp_dir().'/impui_'.bin2hex(random_bytes(4));
    config(['gnucash.import_dir' => $dir]);
    register_shutdown_function(function () use ($dir) {
        foreach (glob($dir.'/files/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir.'/files');
        foreach (glob($dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    });

    return $dir;
}

/** Uploads a CSV and returns its token. */
function impToken(string $csv = IMP_CSV): string
{
    return app(ImportFiles::class)->store(impUpload($csv)->getRealPath(), 'bank.csv');
}

function impSavedPreset(string $name = 'Test bank'): void
{
    $m = impMapping(['name' => $name]);
    $m->accountGuid = accountGuid(IMP_CHECKING);
    $m->accountName = IMP_CHECKING;
    app(PresetStore::class)->put($m);
}

/** The wizard on the layout page, or (default) already past it: saved settings picked, which also picks the account. */
function impWizard(string $csv = IMP_CSV, bool $review = true)
{
    impDir();
    impSavedPreset();
    $c = Livewire::test(ImportWizard::class, ['token' => impToken($csv)]);

    return $review ? $c->call('applyPreset', 'Test bank')->call('preview')->assertSet('step', 'review') : $c;
}

function impRows($c): array
{
    return collect($c->instance()->render()->getData()['rows'])->keyBy('payee')->all();
}

/** Every row on the page, in order (impRows() keys by description, so the two identical "New Vendor" lines collapse). */
function impEveryRow($c): array
{
    return $c->instance()->render()->getData()['rows'];
}

// --- start page and uploads --------------------------------------------------------------------------------------

it('shows the import page, which asks only for a file, plus the saved settings and a nav link', function () {
    writableBook();
    impDir();
    impSavedPreset();
    $this->get(route('import'))->assertOk()->assertSee('Select a file')->assertSee('Test bank')
        ->assertDontSee('Import into this account')->assertSeeHtml('href="'.route('import').'"');
});

it('takes an uploaded file and goes to its page, without asking which account', function () {
    writableBook();
    $dir = impDir();
    $res = $this->post(route('import.upload'), ['csv' => impUpload(IMP_CSV)]);
    $res->assertRedirect();
    $token = basename(parse_url($res->headers->get('Location'), PHP_URL_PATH));
    expect($token)->toMatch('/^[0-9a-f]{32}$/')->and(is_file("$dir/files/$token.csv"))->toBeTrue()
        ->and(file_get_contents("$dir/files/$token.csv"))->toBe(IMP_CSV);
    $this->get(route('import.show', $token))->assertOk()->assertSee('bank.csv')->assertSee('No Settings')->assertSee('Choose the account…');
});

it('refuses uploads it cannot use, with a message', function (string $case, string $needle) {
    writableBook();
    impDir();
    config(['gnucash.import_max_kb' => 1]);
    $post = match ($case) {
        'no file' => [],
        'an empty file' => ['csv' => impUpload('')],
        'a file over the limit' => ['csv' => impUpload(str_repeat('x,y,z'."\n", 400))],
    };
    $this->post(route('import.upload'), $post)->assertRedirect(route('import'))->assertSessionHas('import_error');
    expect(session('import_error'))->toContain($needle);
})->with([
    ['no file', 'Choose a CSV file'],
    ['an empty file', 'empty'],
    ['a file over the limit', 'larger than 1 KB'],
]);

it('forgets uploads after a day, and 404s a token that is unknown or malformed', function () {
    writableBook();
    $dir = impDir();
    $old = impToken();
    touch("$dir/files/$old.csv", time() - 90000);
    touch("$dir/files/$old.json", time() - 90000);
    impToken();                                                       // storing prunes
    expect(is_file("$dir/files/$old.csv"))->toBeFalse();
    $this->get(route('import.show', $old))->assertNotFound();
    $this->get('/import/not-a-token')->assertNotFound();
    $this->get('/import/'.str_repeat('0', 32))->assertNotFound();
});

it('brings in the settings from a GnuCash state file and reports what it skipped', function () {
    writableBook();
    impDir();
    $res = $this->post(route('import.presets'), ['gcm' => impUpload(gcmSample(), 'Book.gnucash.gcm')]);
    $res->assertRedirect(route('import'));
    expect(session('import_notice'))->toContain('Imported 3 saved settings')->toContain('Bank Checking')->toContain('Skipped "Splits"')
        ->and(array_keys(app(PresetStore::class)->all()))->toBe(['Bank Checking', 'Card', 'Euro Bank']);
    $this->get(route('import'))->assertSee('Bank Checking')->assertSee('Euro Bank');
});

it('refuses a state file with no CSV settings and deletes a saved setting on request', function () {
    writableBook();
    impDir();
    $this->post(route('import.presets'), ['gcm' => impUpload("[Window State]\nwidth=1\n")])->assertSessionHas('import_error');
    $this->post(route('import.presets'), [])->assertSessionHas('import_error');
    impSavedPreset();
    $this->post(route('import.presets.delete'), ['name' => 'Test bank'])->assertRedirect(route('import'));
    expect(app(PresetStore::class)->all())->toBe([]);
    $this->post(route('import.presets.delete'), ['name' => ['x']])->assertRedirect(route('import'));   // junk is ignored
});

// --- the layout page (GnuCash's "Import Preview") ----------------------------------------------------------------

it('starts on the layout page with a guess, no settings and no account, like GnuCash', function () {
    writableBook();
    impWizard(review: false)
        ->assertSet('step', 'map')->assertSet('accountGuid', '')->assertSet('presetName', '')
        ->assertSet('map.skipTop', 1)->assertSet('map.roles', ['date', 'description', 'amount'])
        ->assertSee('How is this file laid out?')->assertSee('No Settings')->assertSee('2026-01-10')
        ->assertSeeHtml('aria-label="Account to import into"');
});

it('asks for the account on the layout page, and will not go on without one', function () {
    writableBook();
    impWizard(review: false)->call('preview')->assertSet('step', 'map')->assertSee('Choose the account the lines are imported into')
        ->set('accountGuid', accountGuid(IMP_CHECKING))->call('preview')->assertSet('step', 'review')->assertSee('PAY CARD ONLINE');
});

it('will not accept a placeholder or an invented account', function (string $guid) {
    writableBook();
    impWizard(review: false)->set('accountGuid', $guid === 'placeholder' ? accountGuid('Assets') : $guid)->call('preview')
        ->assertSet('step', 'map')->assertSee('Choose the account');
})->with(['placeholder', str_repeat('0', 32), 'nonsense']);

it('picking a saved setting fills in the layout and the account', function () {
    writableBook();
    impWizard(review: false)->call('applyPreset', 'Test bank')
        ->assertSet('presetName', 'Test bank')->assertSet('accountGuid', accountGuid(IMP_CHECKING))->assertSet('map.skipTop', 1)
        ->call('applyPreset', '')->assertSet('presetName', '')->assertSet('accountGuid', accountGuid(IMP_CHECKING));   // "No Settings" leaves the account
});

it('finds the account of a saved setting by name when its id is not in this book', function () {
    writableBook();
    impDir();
    $m = impMapping(['name' => 'Copied']);
    $m->accountGuid = str_repeat('a', 32);              // an id from some other book
    $m->accountName = IMP_CHECKING;
    app(PresetStore::class)->put($m);
    Livewire::test(ImportWizard::class, ['token' => impToken()])->call('applyPreset', 'Copied')->assertSet('accountGuid', accountGuid(IMP_CHECKING));
});

it('leaves the account alone when a saved setting names none that exists here', function () {
    writableBook();
    impDir();
    $m = impMapping(['name' => 'Elsewhere']);
    $m->accountName = 'Assets:Nowhere';
    app(PresetStore::class)->put($m);
    Livewire::test(ImportWizard::class, ['token' => impToken()])->call('applyPreset', 'Elsewhere')->assertSet('accountGuid', '');
});

it('offers the settings last used for an account once it is chosen', function () {
    writableBook();
    impWizard(review: false)->set('accountGuid', accountGuid(IMP_CHECKING))
        ->assertSee('You last used the settings “Test bank” for this account')
        ->call('applyPreset', 'Test bank')->assertDontSee('You last used the settings');
});

it('will not go on to the review until a date and an amount are chosen', function () {
    writableBook();
    impWizard(review: false)->set('accountGuid', accountGuid(IMP_CHECKING))
        ->set('map.roles', ['none', 'description', 'none'])->call('preview')
        ->assertSet('step', 'map')->assertSee('Choose which column holds the date')->assertSee('Choose which column holds the amount');
});

it('lets the user change how the file is read and see the effect', function () {
    writableBook();
    impWizard()->call('editMapping')->assertSet('step', 'map')
        ->set('map.skipTop', 2)->call('preview')                      // skipping the first data line too
        ->assertDontSee('DEPOSIT CASH')->assertSee('PAY CARD ONLINE');
});

it('shows a message instead of a page when the file cannot be read at all', function () {
    writableBook();
    impDir();
    Livewire::test(ImportWizard::class, ['token' => impToken("PK\x03\x04\0\0binary")])->assertSee('binary data');
});

// --- the review page ---------------------------------------------------------------------------------------------

it('shows every line, what it is, and what will happen to it', function () {
    writableBook();
    impWizard()->assertSee('DEPOSIT CASH')->assertSee('Already in book')->assertSee('Possible duplicate')
        ->assertSee('“Pay card”')->assertSee('is not an amount')->assertSee('300.00')->assertSee('-75.25')
        ->assertSee('Import 4 new and mark 1 cleared');
});

it('imports the lines, then lands on the account with a summary', function () {
    $path = writableBook();
    $before = (int) sqlite($path)->query('select count(*) from transactions')->fetchColumn();
    $c = impWizard();
    $token = $c->get('token');
    foreach (impEveryRow($c) as $r) {
        if ($r['action'] === 'add') {
            $c->set("edits.{$r['i']}.category", 'Expenses:Food');
        }
    }
    $c->call('import')->assertHasNoErrors()->assertRedirect(route('accounts.show', accountGuid(IMP_CHECKING)));
    expect((int) sqlite($path)->query('select count(*) from transactions')->fetchColumn())->toBe($before + 4)
        ->and(session('import_notice'))->toContain('4 transactions added')->toContain('1 existing transaction marked cleared')
        ->and(app(ImportFiles::class)->load($token))->toBeNull();                                // the upload is forgotten
    $this->get(route('accounts.show', accountGuid(IMP_CHECKING)))->assertSee('Import finished: 4 transactions added');
    expect(app(PresetStore::class)->forAccount(accountGuid(IMP_CHECKING))->name)->toBe('Test bank');
});

it('marks the lines that need attention and imports nothing when one is wrong', function () {
    $path = writableBook();
    $c = impWizard();
    $digest = bookDigest($path);
    $new = collect(impRows($c))->firstWhere('status', 'new');
    $c->set("edits.{$new['i']}.category", 'Expenses:Nowhere')->call('import')
        ->assertSee('attention')->assertSee('No account with that exact name');
    expect(bookDigest($path))->toBe($digest);
});

it('lets the user choose, per line, what happens to it', function () {
    $path = writableBook();
    $c = impWizard();
    $rows = impRows($c);
    // the "possible duplicate": mark the existing transaction cleared instead of adding a new one
    $c->set("edits.{$rows['Something else']['i']}.action", 'clear')->assertSee('Import 3 new and mark 2 cleared');
    foreach (impEveryRow($c) as $r) {                                // skip everything that is new
        if ($r['status'] === 'new') {
            $c->set("edits.{$r['i']}.action", 'skip');
        }
    }
    $c->assertSee('Import 0 new and mark 2 cleared')->call('import')->assertRedirect();
    expect((int) sqlite($path)->query("select count(*) from splits where reconcile_state = 'c' and account_guid = '".accountGuid(IMP_CHECKING)."'")->fetchColumn())->toBe(4);
});

it('ignores a choice the page never offered', function () {
    writableBook();
    $c = impWizard();
    $rows = impRows($c);
    // "clear" on a line with nothing to clear, "add" on an unreadable line, anything on a made-up value
    $c->set("edits.{$rows['New Vendor']['i']}.action", 'clear')
        ->set("edits.{$rows['Weird']['i']}.action", 'add')
        ->set("edits.{$rows['Total']['i']}.action", 'add')
        ->set("edits.{$rows['DEPOSIT CASH']['i']}.action", 'rm -rf');
    $effective = impRows($c);
    expect($effective['New Vendor']['action'])->toBe('add')->and($effective['Weird']['action'])->toBe('skip')
        ->and($effective['Total']['action'])->toBe('skip')->and($effective['DEPOSIT CASH']['action'])->toBe('skip');
});

it('fills every empty category from one box, but only with an account that exists', function () {
    $path = writableBook();
    $c = impWizard();
    $c->set('bulkCategory', 'Expenses:Nope')->call('fillEmpty')->assertSee('is not an account in this book');
    $c->set('bulkCategory', '')->call('fillEmpty')->assertSee('Type the category');
    $c->set('bulkCategory', 'Expenses:Supplies')->call('fillEmpty')->assertSet('failure', null);
    $c->call('import')->assertRedirect();
    $n = (int) sqlite($path)->query("select count(*) from transactions t join splits s on s.tx_guid = t.guid where s.account_guid = '".accountGuid('Expenses:Supplies')."' and t.description in ('COSTCO WHOLESALE','New Vendor')")->fetchColumn();
    expect($n)->toBe(3);
});

it('saves the settings under a name, with the account, for next time', function () {
    writableBook();
    impWizard(review: false)->set('accountGuid', accountGuid(IMP_CHECKING))
        ->set('presetName', 'My new bank')->call('savePreset')->assertSee('Saved the settings "My new bank"')
        ->set('presetName', '  ')->call('savePreset')->assertSee('Give the settings a name');
    $m = app(PresetStore::class)->get('My new bank');
    expect($m->roles)->toBe(['date', 'description', 'amount'])->and($m->accountName)->toBe(IMP_CHECKING)
        ->and($m->accountGuid)->toBe(accountGuid(IMP_CHECKING));
});

it('can save settings before an account is chosen', function () {
    writableBook();
    impWizard(review: false)->set('presetName', 'No account yet')->call('savePreset')->assertSee('Saved the settings');
    expect(app(PresetStore::class)->get('No account yet')->accountGuid)->toBeNull();
});

it('shows the lines but disables Import when the book is read-only or locked', function () {
    $path = writableBook();
    impDir();
    impSavedPreset();
    $token = impToken();
    $open = fn () => Livewire::test(ImportWizard::class, ['token' => $token])->call('applyPreset', 'Test bank')->call('preview');
    config(['gnucash.writable' => false]);
    $open()->assertSee('Read-only')->assertSee('turned off')->assertSee('DEPOSIT CASH')->assertSeeHtml('disabled');
    config(['gnucash.writable' => true]);
    sqlite($path)->exec("insert into gnclock values ('otherhost', 7)");
    $open()->assertSee('locked by otherhost');
});

it('escapes everything it shows from the file', function () {
    writableBook();
    impWizard("Date,Description,Amount\n2026-02-01,<script>alert(1)</script>,-5.00\n")
        ->assertDontSeeHtml('<script>alert(1)</script>')->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;');
});

it('pages through a long file', function () {
    writableBook();
    $csv = "Date,Description,Amount\n".implode("\n", array_map(fn ($i) => '2026-02-'.str_pad((string) (($i % 27) + 1), 2, '0', STR_PAD_LEFT).",Line number {$i},-".(100 + $i).'.00', range(1, 130)))."\n";
    impWizard($csv)
        ->assertSee('Page 1 of 2')->assertSee('Line number 100')->assertDontSee('Line number 101')
        ->call('goto', 2)->assertSee('Line number 130')->assertDontSee('Line number 100')
        ->call('goto', 99)->assertSee('Page 2 of 2')
        ->call('setShow', 'imported')->assertSee('No lines to show here');
});

it('takes the account from a saved setting by its id alone', function () {
    writableBook();
    impDir();
    $m = impMapping(['name' => 'Id only']);
    $m->accountGuid = accountGuid(IMP_CHECKING);                      // no account name saved with it
    app(PresetStore::class)->put($m);
    Livewire::test(ImportWizard::class, ['token' => impToken()])->call('applyPreset', 'Id only')->assertSet('accountGuid', accountGuid(IMP_CHECKING));
});
