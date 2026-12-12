<?php

use App\Gnucash\Receipts\ReceiptStore;
use App\Gnucash\Write\BookLocked;
use App\Gnucash\Write\TransactionWriter;
use App\Gnucash\Write\WriteRejected;
use App\Livewire\Register;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

/** Tiny but genuine files, so detection by content is exercised for real. */
function sample(string $kind): string
{
    return match ($kind) {
        'png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='),
        'gif' => base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'),
        'jpg' => base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/yQALCAABAAEBAREA/8wABgAQEAX/2gAIAQEAAD8A0s8g/9k='),
        'webp' => base64_decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA=='),
        'pdf' => "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 10 10]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n",
    };
}

/** An upload backed by a real temp file (UploadedFile::fake() deletes its file when the object is released). */
function uploadBytes(string $bytes, string $name): UploadedFile
{
    $p = tempnam(sys_get_temp_dir(), 'rcpt');
    file_put_contents($p, $bytes);
    register_shutdown_function(fn () => @unlink($p));

    return new UploadedFile($p, $name, null, UPLOAD_ERR_OK, true);
}

function upload(string $kind, string $name = 'scan'): UploadedFile
{
    return uploadBytes(sample($kind), $name);
}

/** A writable book plus an empty, writable receipts folder. Returns [book path, receipts dir]. */
function rcptSetup(): array
{
    $path = writableBook();

    return [$path, receiptsDir([])];
}

function rcptTx(string $path, string $desc): string
{
    $pdo = sqlite($path);

    return (string) $pdo->query('select guid from transactions where description='.$pdo->quote($desc).' order by post_date limit 1')->fetchColumn();
}

function rcptLink(string $path, string $tx): ?string
{
    $v = sqlite($path)->query("select string_val from slots where obj_guid='$tx' and name='assoc_uri'")->fetchColumn();

    return $v === false ? null : $v;
}

function rcptFiles(string $dir): array
{
    return array_values(array_map('basename', array_filter(glob($dir.'/*') ?: [], 'is_file')));
}

// =================================================================== storing

it('attaches a PDF: file stored under a generated name, linked the way GnuCash links it', function () {
    [$path, $dir] = rcptSetup();
    $tx = rcptTx($path, 'Deposit cash');
    $date = str_replace('-', '', substr(sqlite($path)->query("select post_date from transactions where guid='$tx'")->fetchColumn(), 0, 10));

    $name = app(TransactionWriter::class)->attachReceipt($tx, uploadBytes(sample('pdf'), 'whatever.pdf')->getRealPath());

    expect($name)->toBe($date.'-deposit-cash.pdf');
    expect(rcptFiles($dir))->toBe([$name]);
    expect(file_get_contents($dir.'/'.$name))->toBe(sample('pdf'));
    expect(rcptLink($path, $tx))->toBe($name);

    // the slot row has exactly the shape GnuCash writes for assoc_uri
    $slot = sqlite($path)->query("select * from slots where obj_guid='$tx' and name='assoc_uri'")->fetch(PDO::FETCH_ASSOC);
    expect($slot)->toMatchArray(['slot_type' => 4, 'int64_val' => 0, 'string_val' => $name, 'timespec_val' => '1970-01-01 00:00:00', 'numeric_val_num' => 0, 'numeric_val_denom' => 1]);
    expect($slot['double_val'])->toBeNull()->and($slot['guid_val'])->toBeNull()->and($slot['gdate_val'])->toBeNull();
});

it('stores every supported type under the right extension, whatever the upload was called', function (string $kind, string $ext, string $clientName) {
    [$path, $dir] = rcptSetup();
    $name = app(TransactionWriter::class)->attachReceipt(rcptTx($path, 'Deposit cash'), uploadBytes(sample($kind), $clientName)->getRealPath());
    expect($name)->toEndWith('.'.$ext);
})->with([
    'pdf' => ['pdf', 'pdf', 'a.pdf'],
    'jpeg' => ['jpg', 'jpg', 'photo.jpeg'],
    'png' => ['png', 'png', 'shot.png'],
    'gif' => ['gif', 'gif', 'x.gif'],
    'webp' => ['webp', 'webp', 'x.webp'],
    'a png called .php' => ['png', 'png', 'evil.php'],
    'a pdf called .jpg' => ['pdf', 'pdf', 'really-a-pdf.jpg'],
    'a jpeg with no extension' => ['jpg', 'jpg', 'IMG_0001'],
]);

it('serves the new receipt straight away', function () {
    [$path, $dir] = rcptSetup();
    $tx = rcptTx($path, 'Deposit cash');
    $name = app(TransactionWriter::class)->attachReceipt($tx, uploadBytes(sample('pdf'), 'a')->getRealPath());
    $res = $this->get(route('receipts.show', ['f' => $name]));
    $res->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($res->headers->get('Content-Security-Policy'))->toContain('sandbox');
});

it('backs the book up first and releases the lock afterwards', function () {
    [$path] = rcptSetup();
    app(TransactionWriter::class)->attachReceipt(rcptTx($path, 'Deposit cash'), uploadBytes(sample('png'), 'a')->getRealPath());
    expect(glob(config('gnucash.backup_dir').'/*.gnucash'))->toHaveCount(1);
    expect((int) sqlite($path)->query('select count(*) from gnclock')->fetchColumn())->toBe(0);
});

it('changes nothing in the book except the one slot', function () {
    [$path] = rcptSetup();
    $tx = rcptTx($path, 'Deposit cash');
    $before = [
        'tx' => sqlite($path)->query('select * from transactions order by guid')->fetchAll(PDO::FETCH_ASSOC),
        'splits' => sqlite($path)->query('select * from splits order by guid')->fetchAll(PDO::FETCH_ASSOC),
        'slots' => (int) sqlite($path)->query('select count(*) from slots')->fetchColumn(),
    ];
    app(TransactionWriter::class)->attachReceipt($tx, uploadBytes(sample('jpg'), 'a')->getRealPath());
    expect(sqlite($path)->query('select * from transactions order by guid')->fetchAll(PDO::FETCH_ASSOC))->toBe($before['tx']);
    expect(sqlite($path)->query('select * from splits order by guid')->fetchAll(PDO::FETCH_ASSOC))->toBe($before['splits']);
    expect((int) sqlite($path)->query('select count(*) from slots')->fetchColumn())->toBe($before['slots'] + 1);
});

it('works on reconciled and split transactions: a link is not a financial change', function () {
    [$path] = rcptSetup();
    $tx = rcptTx($path, 'Costco');
    sqlite($path)->exec("update splits set reconcile_state='y' where tx_guid='$tx'");
    app(TransactionWriter::class)->attachReceipt($tx, uploadBytes(sample('pdf'), 'a')->getRealPath());
    expect(rcptLink($path, $tx))->toEndWith('-costco.pdf');
});

// =================================================================== naming

it('names files from the date and payee, and never overwrites', function () {
    [$path, $dir] = rcptSetup();
    $pdo = sqlite($path);
    $txs = $pdo->query('select guid from transactions order by guid limit 3')->fetchAll(PDO::FETCH_COLUMN);
    // three transactions that share date and payee
    $pdo->exec("update transactions set post_date='2026-04-02 10:59:00', description='Same Payee' where guid in ('{$txs[0]}','{$txs[1]}','{$txs[2]}')");
    $w = app(TransactionWriter::class);
    $a = $w->attachReceipt($txs[0], uploadBytes(sample('pdf'), 'a')->getRealPath());
    $b = $w->attachReceipt($txs[1], uploadBytes(sample('png'), 'b')->getRealPath());    // other type: no clash
    $c = $w->attachReceipt($txs[2], uploadBytes(sample('pdf'), 'c')->getRealPath());    // same type again: numbered
    expect($a)->toBe('20260402-same-payee.pdf')->and($b)->toBe('20260402-same-payee.png')->and($c)->toBe('20260402-same-payee-2.pdf');
    expect(rcptFiles($dir))->toEqualCanonicalizing([$a, $b, $c]);
    expect(file_get_contents($dir.'/'.$a))->toBe(sample('pdf'));   // the first file was not overwritten
});

it('numbers a name that would collide with an existing file', function () {
    [$path, $dir] = rcptSetup();
    $tx = rcptTx($path, 'Deposit cash');
    $date = str_replace('-', '', substr(sqlite($path)->query("select post_date from transactions where guid='$tx'")->fetchColumn(), 0, 10));
    file_put_contents("$dir/$date-deposit-cash.pdf", 'someone else\'s receipt');
    $name = app(TransactionWriter::class)->attachReceipt($tx, uploadBytes(sample('pdf'), 'a')->getRealPath());
    expect($name)->toBe("$date-deposit-cash-2.pdf")->and(file_get_contents("$dir/$date-deposit-cash.pdf"))->toBe("someone else's receipt");
});

it('never reuses a name the book already points at, even if that file is missing', function () {
    [$path, $dir] = rcptSetup();
    $tx = rcptTx($path, 'Deposit cash');
    $other = rcptTx($path, 'Costco');
    $date = str_replace('-', '', substr(sqlite($path)->query("select post_date from transactions where guid='$tx'")->fetchColumn(), 0, 10));
    sqlite($path)->exec("insert into slots (obj_guid,name,slot_type,int64_val,string_val,timespec_val,numeric_val_num,numeric_val_denom) values ('$other','assoc_uri',4,0,'$date-deposit-cash.pdf','1970-01-01 00:00:00',0,1)");
    expect(app(TransactionWriter::class)->attachReceipt($tx, uploadBytes(sample('pdf'), 'a')->getRealPath()))->toBe("$date-deposit-cash-2.pdf");
});

it('builds safe slugs from awkward payees', function (string $payee, string $slug) {
    expect(app(ReceiptStore::class)->slug($payee))->toBe($slug);
})->with([
    'apostrophe' => ["Joe's Diner #4", 'joes-diner-4'],
    'accents' => ['Café Müller', 'cafe-muller'],
    'path traversal' => ['../../etc/passwd', 'etc-passwd'],
    'slashes and dots' => ['a/b\\c..d', 'a-b-c-d'],
    'bank memo punctuation' => ['STRIPE DES:TRANSFER ID:ST-S2K7', 'stripe-des-transfer-id-st-s2k7'],
    'typographic apostrophe' => ['Joe’s', 'joes'],
    'only symbols' => ['***', 'receipt'],
    'empty' => ['', 'receipt'],
    'null byte' => ["x\0y", 'xy'],
    'leading dot' => ['.htaccess', 'htaccess'],
    'long' => [str_repeat('word ', 30), 'word-word-word-word-word-word-word-word'],
    'unicode only' => ['日本語', 'ri-ben-yu'],
]);

it('keeps every stored name inside the folder and free of anything but [a-z0-9.-]', function () {
    [$path, $dir] = rcptSetup();
    $pdo = sqlite($path);
    $tx = rcptTx($path, 'Deposit cash');
    $pdo->exec("update transactions set description='../../../evil\"; rm -rf / #\x01' where guid='$tx'");
    $name = app(TransactionWriter::class)->attachReceipt($tx, uploadBytes(sample('pdf'), '../../x.pdf')->getRealPath());
    expect($name)->toMatch('/^\d{8}-[a-z0-9-]+\.pdf$/')->and(rcptFiles($dir))->toBe([$name]);
});

// =================================================================== rejecting

it('refuses files that are not receipts, writing and storing nothing', function (string $bytes, string $clientName, string $message) {
    [$path, $dir] = rcptSetup();
    $digest = bookDigest($path);
    $tx = rcptTx($path, 'Deposit cash');
    try {
        app(TransactionWriter::class)->attachReceipt($tx, uploadBytes($bytes, $clientName)->getRealPath());
        $this->fail('expected a rejection');
    } catch (WriteRejected $e) {
        expect($e->errors['file'])->toContain($message);
    }
    expect(rcptFiles($dir))->toBe([])->and(bookDigest($path))->toBe($digest)->and(glob(config('gnucash.backup_dir').'/*'))->toBe([]);
})->with([
    'plain text' => ["just some notes\n", 'a.pdf', 'Only PDF, JPEG'],
    'html' => ['<html><script>alert(1)</script></html>', 'a.jpg', 'Only PDF, JPEG'],
    'svg' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'a.png', 'Only PDF, JPEG'],
    'php' => ['<?php system($_GET["c"]);', 'shell.php', 'Only PDF, JPEG'],
    'executable' => ["\x7fELF\x02\x01\x01\x00".str_repeat("\0", 64), 'a.pdf', 'Only PDF, JPEG'],
    'zip' => ["PK\x03\x04".str_repeat("\0", 64), 'a.pdf', 'Only PDF, JPEG'],
    'empty' => ['', 'a.pdf', 'empty'],
    'png signature, nothing else' => ["\x89PNG\r\n\x1a\n", 'a.png', 'Only PDF, JPEG'],
    'gif that is 0x0' => ['GIF89a'.str_repeat("\0", 30), 'a.gif', 'valid image'],
    'png that is 0x0' => ["\x89PNG\r\n\x1a\n\0\0\0\rIHDR".str_repeat("\0", 17), 'a.png', 'valid image'],
    'webp magic, garbage body' => ["RIFF\x10\0\0\0WEBPVP8 ".str_repeat("\0", 8), 'a.webp', 'valid image'],
    'pdf extension, no %PDF- inside' => [str_repeat('x', 200), 'a.pdf', 'Only PDF, JPEG'],
    'jpeg magic, garbage body' => ["\xff\xd8\xff\xe0".str_repeat('x', 40), 'a.jpg', 'valid image'],
]);

it('refuses a file over the size limit', function () {
    [$path, $dir] = rcptSetup();
    config(['gnucash.receipt_max_kb' => 1]);
    $big = sample('pdf').str_repeat(' ', 2048);
    try {
        app(TransactionWriter::class)->attachReceipt(rcptTx($path, 'Deposit cash'), uploadBytes($big, 'big.pdf')->getRealPath());
        $this->fail('expected a rejection');
    } catch (WriteRejected $e) {
        expect($e->errors['file'])->toBe('That file is too large (the limit is 1 KB).');
    }
    expect(rcptFiles($dir))->toBe([]);
});

it('accepts a file exactly at the limit', function () {
    [$path] = rcptSetup();
    config(['gnucash.receipt_max_kb' => 1]);
    $pdf = sample('pdf').str_repeat(' ', 1024 - strlen(sample('pdf')));
    expect(strlen($pdf))->toBe(1024);
    expect(app(TransactionWriter::class)->attachReceipt(rcptTx($path, 'Deposit cash'), uploadBytes($pdf, 'edge.pdf')->getRealPath()))->toEndWith('.pdf');
});

it('says so when the receipts folder is missing or read-only', function () {
    [$path, $dir] = rcptSetup();
    $tx = rcptTx($path, 'Deposit cash');
    $f = uploadBytes(sample('pdf'), 'a')->getRealPath();

    config(['gnucash.receipts_path' => $dir.'/does-not-exist']);
    expect(fn () => app(TransactionWriter::class)->attachReceipt($tx, $f))->toThrow(WriteRejected::class, 'does not exist');

    config(['gnucash.receipts_path' => $dir]);
    chmod($dir, 0555);
    if (is_writable($dir)) {
        chmod($dir, 0755);
        $this->markTestSkipped('Running as a user that ignores directory permissions');
    }
    try {
        app(TransactionWriter::class)->attachReceipt($tx, $f);
        $this->fail('expected a rejection');
    } catch (WriteRejected $e) {
        expect($e->errors['file'])->toContain('read-only');
    } finally {
        chmod($dir, 0755);
    }
    expect(rcptLink($path, $tx))->toBeNull();
});

it('reports a transaction that no longer exists, leaving no file behind', function () {
    [, $dir] = rcptSetup();
    expect(fn () => app(TransactionWriter::class)->attachReceipt(str_repeat('0', 32), uploadBytes(sample('pdf'), 'a')->getRealPath()))
        ->toThrow(\App\Gnucash\Write\ConflictDetected::class);
    expect(rcptFiles($dir))->toBe([]);
});

// =================================================================== safety of the write

it('stores no file when another program holds the lock', function () {
    [$path, $dir] = rcptSetup();
    sqlite($path)->exec("insert into gnclock values ('otherhost', 859)");
    $digest = bookDigest($path);
    expect(fn () => app(TransactionWriter::class)->attachReceipt(rcptTx($path, 'Deposit cash'), uploadBytes(sample('pdf'), 'a')->getRealPath()))->toThrow(BookLocked::class);
    expect(rcptFiles($dir))->toBe([])->and(bookDigest($path))->toBe($digest);
});

it('stores no file when editing is switched off', function () {
    [$path, $dir] = rcptSetup();
    config(['gnucash.writable' => false]);
    expect(fn () => app(TransactionWriter::class)->attachReceipt(rcptTx($path, 'Deposit cash'), uploadBytes(sample('pdf'), 'a')->getRealPath()))->toThrow(WriteRejected::class);
    expect(rcptFiles($dir))->toBe([]);
});

it('removes the copied file if the database write then fails', function () {
    [$path, $dir] = rcptSetup();
    $tx = rcptTx($path, 'Deposit cash');
    sqlite($path)->exec("create trigger boom before insert on slots when new.name='assoc_uri' begin select raise(abort,'boom'); end");
    expect(fn () => app(TransactionWriter::class)->attachReceipt($tx, uploadBytes(sample('pdf'), 'a')->getRealPath()))
        ->toThrow(\Illuminate\Database\QueryException::class);
    sqlite($path)->exec('drop trigger boom');
    expect(rcptFiles($dir))->toBe([])->and(rcptLink($path, $tx))->toBeNull();
    expect((int) sqlite($path)->query('select count(*) from gnclock')->fetchColumn())->toBe(0);
});

// =================================================================== replace and remove

it('replaces a link, keeping only one, and leaves the old file in the folder', function () {
    [$path, $dir] = rcptSetup();
    $tx = rcptTx($path, 'Deposit cash');
    $w = app(TransactionWriter::class);
    $first = $w->attachReceipt($tx, uploadBytes(sample('pdf'), 'a')->getRealPath());
    $second = $w->attachReceipt($tx, uploadBytes(sample('png'), 'b')->getRealPath());
    expect($second)->not->toBe($first)->and(rcptLink($path, $tx))->toBe($second);
    expect((int) sqlite($path)->query("select count(*) from slots where obj_guid='$tx' and name='assoc_uri'")->fetchColumn())->toBe(1);
    expect(rcptFiles($dir))->toEqualCanonicalizing([$first, $second]);
});

it('removes a link but never deletes the file', function () {
    [$path, $dir] = rcptSetup();
    $tx = rcptTx($path, 'Deposit cash');
    $w = app(TransactionWriter::class);
    $name = $w->attachReceipt($tx, uploadBytes(sample('pdf'), 'a')->getRealPath());
    expect($w->detachReceipt($tx))->toBeTrue();
    expect(rcptLink($path, $tx))->toBeNull()->and(rcptFiles($dir))->toBe([$name]);
});

it('treats removing a link that is not there as a harmless no-op, taking no backup', function () {
    [$path] = rcptSetup();
    expect(app(TransactionWriter::class)->detachReceipt(rcptTx($path, 'Deposit cash')))->toBeFalse();
    expect(glob(config('gnucash.backup_dir').'/*'))->toBe([]);
});

it('refuses to remove a link while another program holds the lock', function () {
    [$path] = rcptSetup();
    $tx = rcptTx($path, 'Deposit cash');
    $w = app(TransactionWriter::class);
    $w->attachReceipt($tx, uploadBytes(sample('pdf'), 'a')->getRealPath());
    sqlite($path)->exec("insert into gnclock values ('otherhost', 859)");
    expect(fn () => $w->detachReceipt($tx))->toThrow(BookLocked::class);
    expect(rcptLink($path, $tx))->not->toBeNull();
});

// =================================================================== HTTP

describe('HTTP', function () {
    it('attaches via the form post, returns to the page, and reports the new name', function () {
        [$path, $dir] = rcptSetup();
        $tx = rcptTx($path, 'Deposit cash');
        $res = $this->from('http://localhost/accounts/abc?q=zzz')->post(route('receipts.store', $tx), ['receipt' => upload('pdf', 'scan.pdf')]);
        $res->assertRedirect('http://localhost/accounts/abc?q=zzz')->assertSessionHas('receipt_notice');
        expect(session('receipt_notice'))->toStartWith('Receipt attached: ')->toEndWith('-deposit-cash.pdf.');
        expect(rcptLink($path, $tx))->toEndWith('-deposit-cash.pdf');
    });

    it('says "replaced" and names the old file that stays behind', function () {
        [$path, $dir] = rcptSetup();
        $tx = rcptTx($path, 'Deposit cash');
        $this->post(route('receipts.store', $tx), ['receipt' => upload('pdf')]);
        $old = rcptLink($path, $tx);
        $this->post(route('receipts.store', $tx), ['receipt' => upload('png')]);
        expect(session('receipt_notice'))->toStartWith('Receipt replaced: ')->toContain("the old file {$old} stays");
    });

    it('removes a link via DELETE', function () {
        [$path, $dir] = rcptSetup();
        $tx = rcptTx($path, 'Deposit cash');
        $this->post(route('receipts.store', $tx), ['receipt' => upload('pdf')]);
        $this->delete(route('receipts.destroy', $tx))->assertSessionHas('receipt_notice');
        expect(rcptLink($path, $tx))->toBeNull();
        $this->delete(route('receipts.destroy', $tx))->assertSessionHas('receipt_notice', 'That transaction has no receipt.');
    });

    it('asks for a file when none is sent', function () {
        [$path] = rcptSetup();
        $this->post(route('receipts.store', rcptTx($path, 'Deposit cash')), [])->assertSessionHas('receipt_error', 'Choose a file to attach.');
    });

    it('turns a rejected upload into a readable message', function () {
        [$path, $dir] = rcptSetup();
        $this->post(route('receipts.store', rcptTx($path, 'Deposit cash')), ['receipt' => uploadBytes('not a receipt', 'a.pdf')])
            ->assertSessionHas('receipt_error', 'Only PDF, JPEG, PNG, GIF and WebP files can be attached.');
        expect(rcptFiles($dir))->toBe([]);
    });

    it('reports PHP-level upload failures in plain words', function () {
        [$path] = rcptSetup();
        $bad = new UploadedFile(tempnam(sys_get_temp_dir(), 'u'), 'big.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true);
        $this->post(route('receipts.store', rcptTx($path, 'Deposit cash')), ['receipt' => $bad])->assertSessionHas('receipt_error', 'That file is larger than the server accepts.');
    });

    it('shows a lock as a message, not an error page', function () {
        [$path] = rcptSetup();
        sqlite($path)->exec("insert into gnclock values ('otherhost', 859)");
        $this->post(route('receipts.store', rcptTx($path, 'Deposit cash')), ['receipt' => upload('pdf')])->assertSessionHas('receipt_error');
        expect(session('receipt_error'))->toContain('locked by otherhost');
    });

    it('only accepts a 32-hex transaction id in the URL', function () {
        rcptSetup();
        $this->post('/transactions/not-a-guid/receipt', [])->assertNotFound();
        $this->post('/transactions/../../etc/receipt', [])->assertNotFound();
    });

    it('never redirects off-site, whatever Referer says', function () {
        [$path] = rcptSetup();
        $res = $this->from('https://evil.example/phish')->post(route('receipts.store', rcptTx($path, 'Deposit cash')), ['receipt' => upload('pdf')]);
        expect($res->headers->get('Location'))->toBe(url('/'));
    });

    it('explains an oversize POST: PHP drops the body before sessions start, so the message travels in the URL', function () {
        rcptSetup();
        // ValidatePostSize is a global middleware; it throws before StartSession runs, so nothing can be flashed.
        config(['gnucash.receipt_max_kb' => 15360]);
        $this->app['router']->post('/transactions/{tx}/receipt', fn () => throw new \Illuminate\Http\Exceptions\PostTooLargeException)->withoutMiddleware('web');
        $res = $this->from('http://localhost/accounts/x?q=zelle')->post('/transactions/'.str_repeat('a', 32).'/receipt');
        $res->assertRedirect('http://localhost/accounts/x?q=zelle&receipt_problem=too_large');
        expect(session('receipt_error'))->toBeNull();   // not relying on the session
    });

    it('shows that message when the page loads with the code, from a fixed code only', function () {
        rcptSetup();
        $guid = accountGuid('Assets:Current Assets:Checking');
        $this->get('/accounts/'.$guid.'?receipt_problem=too_large')->assertSee('That file is too large (the limit is 15 MB).');
        // arbitrary text in the URL is never echoed; unknown codes show nothing
        $this->get('/accounts/'.$guid.'?receipt_problem=<script>alert(1)</script>')->assertDontSee('alert(1)', false)->assertDontSee('too large');
        $this->get('/accounts/'.$guid.'?receipt_problem[]=too_large')->assertOk()->assertDontSee('too large');
    });

    it('does not bounce an oversize POST to another site', function () {
        rcptSetup();
        $this->app['router']->post('/transactions/{tx}/receipt', fn () => throw new \Illuminate\Http\Exceptions\PostTooLargeException)->withoutMiddleware('web');
        $res = $this->from('https://evil.example/x')->post('/transactions/'.str_repeat('a', 32).'/receipt');
        expect($res->headers->get('Location'))->toBe(url('/').'?receipt_problem=too_large');
    });
});

// =================================================================== the register page

describe('register controls', function () {
    it('offers attach on every row and replace/remove where a receipt exists, when editing is possible', function () {
        [$path] = rcptSetup();
        $tx = rcptTx($path, 'Deposit cash');
        $c = Livewire::test(Register::class, ['guid' => accountGuid('Assets:Current Assets:Checking')]);
        $c->assertSeeHtml('title="Attach a receipt"')->assertDontSeeHtml('title="Replace the receipt"')->assertDontSeeHtml('title="Remove the receipt link"');
        $c->assertSeeHtml('action="'.route('receipts.store', $tx).'"')->assertSeeHtml('enctype="multipart/form-data"')->assertSeeHtml('name="_token"');

        app(TransactionWriter::class)->attachReceipt($tx, uploadBytes(sample('pdf'), 'a')->getRealPath());
        $c = Livewire::test(Register::class, ['guid' => accountGuid('Assets:Current Assets:Checking')]);
        $c->assertSeeHtml('title="Replace the receipt"')->assertSeeHtml('title="Remove the receipt link"')
            ->assertSeeHtml('action="'.route('receipts.destroy', $tx).'"')->assertSeeHtml('name="_method" value="DELETE"');
        // the paperclip link now works
        $c->assertSeeHtml(route('receipts.show', ['f' => rcptLink($path, $tx)]));
    });

    it('hides every receipt control on a read-only book', function () {
        [$path] = rcptSetup();
        config(['gnucash.writable' => false]);
        Livewire::test(Register::class, ['guid' => accountGuid('Assets:Current Assets:Checking')])
            ->assertDontSeeHtml('title="Attach a receipt"')->assertDontSeeHtml('enctype="multipart/form-data"');
    });

    it('shows the notice and error flashed by an upload', function () {
        [$path] = rcptSetup();
        session()->flash('receipt_notice', 'Receipt attached: x.pdf.');
        Livewire::test(Register::class, ['guid' => accountGuid('Assets:Current Assets:Checking')])->assertSee('Receipt attached: x.pdf.');
        session()->flash('receipt_error', 'Only PDF, JPEG, PNG, GIF and WebP files can be attached.');
        Livewire::test(Register::class, ['guid' => accountGuid('Assets:Current Assets:Checking')])->assertSee('Only PDF, JPEG');
    });
});

it('a newly attached receipt clears the missing-file warning when it replaces a dead link', function () {
    [$path, $dir] = rcptSetup();
    $tx = rcptTx($path, 'Deposit cash');
    $missing = fn () => collect(app(\App\Gnucash\Health\HealthService::class)->run())->firstWhere('code', 'missing_receipts')->total;
    $baseline = $missing();                       // the fixture already has one dead link of its own
    sqlite($path)->exec("insert into slots (obj_guid,name,slot_type,int64_val,string_val,timespec_val,numeric_val_num,numeric_val_denom) values ('$tx','assoc_uri',4,0,'gone.pdf','1970-01-01 00:00:00',0,1)");
    expect($missing())->toBe($baseline + 1);
    app(TransactionWriter::class)->attachReceipt($tx, uploadBytes(sample('pdf'), 'a')->getRealPath());
    expect($missing())->toBe($baseline);
});
