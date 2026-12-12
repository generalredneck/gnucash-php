<?php

namespace App\Gnucash\Receipts;

use App\Gnucash\Write\WriteRejected;
use Closure;
use Illuminate\Support\Str;

/**
 * Puts receipt files into the receipts folder, safely.
 *
 * - What a file IS is decided from its bytes, never from the name the browser sent.
 * - The stored name is ours: "YYYYMMDD-payee-words.ext" built from the transaction, so no user-supplied
 *   path or extension ever reaches the filesystem.
 * - Existing files are never overwritten or deleted, and a name the book already points at is never reused
 *   (even if that file is missing), so one transaction's receipt cannot silently become another's.
 */
class ReceiptStore
{
    /** Detected content type => the extension we store it under. */
    public const TYPES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    private const MAX_SLUG = 40;

    private const MAX_SUFFIX = 99;

    public function maxBytes(): int
    {
        return max(1, (int) config('gnucash.receipt_max_kb')) * 1024;
    }

    /** The receipts folder, or null when it is not configured, missing or not a directory. */
    public function directory(): ?string
    {
        $dir = realpath((string) config('gnucash.receipts_path'));

        return $dir !== false && is_dir($dir) ? $dir : null;
    }

    /** Why a file cannot be stored right now (missing / read-only folder), or null. */
    public function directoryProblem(): ?string
    {
        $dir = $this->directory();
        if ($dir === null) {
            return 'The receipts folder does not exist. Check GNUCASH_RECEIPTS_PATH / GNUCASH_RECEIPTS_HOST.';
        }
        if (! is_writable($dir)) {
            return 'The receipts folder is read-only, so files cannot be added. Mount it read-write (see the README).';
        }

        return null;
    }

    /**
     * Check an uploaded file and return the extension it will be stored under.
     *
     * @throws WriteRejected
     */
    public function inspect(string $path): string
    {
        if (($problem = $this->directoryProblem()) !== null) {
            throw WriteRejected::because($problem, 'file');
        }
        if (! is_file($path) || ! is_readable($path)) {
            throw WriteRejected::because('The upload could not be read. Try again.', 'file');
        }
        $size = filesize($path);
        if ($size === 0) {
            throw WriteRejected::because('That file is empty.', 'file');
        }
        if ($size === false || $size > $this->maxBytes()) {
            throw WriteRejected::because('That file is too large (the limit is '.$this->humanMax().').', 'file');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        $ext = self::TYPES[$mime] ?? null;
        if ($ext === null) {
            throw WriteRejected::because('Only PDF, JPEG, PNG, GIF and WebP files can be attached.', 'file');
        }
        // A second, independent look: images must decode as that image type, PDFs must start like a PDF.
        if ($ext === 'pdf') {
            $head = (string) file_get_contents($path, false, null, 0, 1024);
            if (! str_contains($head, '%PDF-')) {
                throw WriteRejected::because('That does not look like a valid PDF.', 'file');
            }
        } else {
            $info = @getimagesize($path);
            if ($info === false || ($info['mime'] ?? '') !== $mime || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
                throw WriteRejected::because('That does not look like a valid image.', 'file');
            }
        }

        return $ext;
    }

    /**
     * Copy the upload into the folder under a fresh name and return that name (no folder part).
     *
     * @param  string  $date  the transaction's posted date, Y-m-d
     * @param  Closure(string): bool  $taken  true when the book already points at that name
     *
     * @throws WriteRejected
     */
    public function place(string $source, string $ext, string $date, string $payee, Closure $taken): string
    {
        $dir = $this->directory();
        if ($dir === null || ! is_writable($dir)) {
            throw WriteRejected::because($this->directoryProblem() ?? 'The receipts folder is not available.', 'file');
        }

        $base = str_replace('-', '', $date).'-'.$this->slug($payee);
        for ($n = 1; $n <= self::MAX_SUFFIX; $n++) {
            $name = $base.($n > 1 ? "-$n" : '').'.'.$ext;
            if ($taken($name)) {
                continue;
            }
            // 'x' = create exclusively: fails instead of overwriting if the name appeared in the meantime.
            $out = @fopen($dir.DIRECTORY_SEPARATOR.$name, 'xb');
            if ($out === false) {
                if (file_exists($dir.DIRECTORY_SEPARATOR.$name)) {
                    continue;
                }
                throw WriteRejected::because('The file could not be written to the receipts folder.', 'file');
            }
            $in = fopen($source, 'rb');
            $copied = $in === false ? false : stream_copy_to_stream($in, $out);
            if (is_resource($in)) {
                fclose($in);
            }
            fclose($out);
            if ($copied === false || $copied !== filesize($source)) {
                @unlink($dir.DIRECTORY_SEPARATOR.$name);
                throw WriteRejected::because('The file could not be written to the receipts folder.', 'file');
            }
            @chmod($dir.DIRECTORY_SEPARATOR.$name, 0644);

            return $name;
        }
        throw WriteRejected::because('Too many receipts share that name already. Rename some in the receipts folder.', 'file');
    }

    /** Remove a file this store just placed (used only to clean up after a failed write). */
    public function discard(string $name): void
    {
        $dir = $this->directory();
        if ($dir !== null && basename($name) === $name && $name !== '' && $name[0] !== '.') {
            @unlink($dir.DIRECTORY_SEPARATOR.$name);
        }
    }

    /** "Joe's Diner #4" => "joes-diner-4": lowercase ASCII words joined by single hyphens, never empty. */
    public function slug(string $payee): string
    {
        // ICU handles any script (including CJK); Str::ascii is the fallback where intl is missing.
        $latin = function_exists('transliterator_transliterate') ? @transliterator_transliterate('Any-Latin; Latin-ASCII', $payee) : false;
        $ascii = str_replace("'", '', Str::ascii(is_string($latin) ? $latin : $payee));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
        $slug = trim(substr($slug, 0, self::MAX_SLUG), '-');

        return $slug === '' ? 'receipt' : $slug;
    }

    /** "15 MB", or "512 KB" below a megabyte. */
    public static function describeLimit(int $kb): string
    {
        if ($kb < 1024) {
            return max(1, $kb).' KB';
        }

        return rtrim(rtrim(number_format($kb / 1024, 1), '0'), '.').' MB';
    }

    private function humanMax(): string
    {
        return self::describeLimit(max(1, (int) config('gnucash.receipt_max_kb')));
    }
}
