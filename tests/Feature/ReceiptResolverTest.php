<?php

use App\Gnucash\Services\ReceiptResolver;

/** A book copy with extra assoc_uri slots attached to the first transaction. */
function bookWithAttachments(array $values): void
{
    $path = tempCopy(fixturePath());
    $pdo = new PDO('sqlite:'.$path);
    $tx = $pdo->query('select guid from transactions limit 1')->fetchColumn();
    $st = $pdo->prepare("insert into slots (obj_guid, name, slot_type, string_val) values (?, 'assoc_uri', 4, ?)");
    foreach ($values as $v) {
        $st->execute([$tx, $v]);
    }
    $pdo = null;
    useBook($path);
}

it('resolves a referenced file', function () {
    $dir = receiptsDir();
    useBook(fixturePath());
    expect(app(ReceiptResolver::class)->pathFor('receipt-1.jpg'))->toBe(realpath($dir.'/receipt-1.jpg'));
});

it('url-decodes names like GnuCash stores them', function () {
    $dir = receiptsDir(["20260213 - Tony's.jpg" => 'x']);
    bookWithAttachments(["20260213%20-%20Tony's.jpg"]);
    expect(app(ReceiptResolver::class)->pathFor("20260213%20-%20Tony's.jpg"))->toBe(realpath($dir."/20260213 - Tony's.jpg"));
});

it('returns null when the file is missing from disk', function () {
    receiptsDir([]);
    useBook(fixturePath());
    expect(app(ReceiptResolver::class)->pathFor('receipt-1.jpg'))->toBeNull();
});

it('refuses names that the book does not reference, even if the file exists', function () {
    receiptsDir(['secret.txt' => 'x', 'receipt-1.jpg' => 'x']);
    useBook(fixturePath());
    expect(app(ReceiptResolver::class)->pathFor('secret.txt'))->toBeNull();
});

it('blocks path traversal even when the book references the value', function (string $evil) {
    $dir = receiptsDir();
    file_put_contents(dirname($dir).'/outside_'.basename($dir).'.txt', 'secret');
    register_shutdown_function(fn () => @unlink(dirname($dir).'/outside_'.basename($dir).'.txt'));
    bookWithAttachments([$evil, str_replace('OUTSIDE', 'outside_'.basename($dir).'.txt', '../OUTSIDE')]);

    expect(app(ReceiptResolver::class)->pathFor($evil))->toBeNull();
    expect(app(ReceiptResolver::class)->pathFor('../outside_'.basename($dir).'.txt'))->toBeNull();
})->with(['../../etc/passwd', '..%2F..%2Fetc%2Fpasswd', '/etc/passwd', "receipt-1.jpg\0.png"]);

it('does not follow a symlink out of the receipts directory', function () {
    $dir = receiptsDir();
    $target = tempnam(sys_get_temp_dir(), 'tgt');
    symlink($target, $dir.'/link.jpg');
    bookWithAttachments(['link.jpg']);
    expect(app(ReceiptResolver::class)->pathFor('link.jpg'))->toBeNull();
    @unlink($dir.'/link.jpg');
    @unlink($target);
});
