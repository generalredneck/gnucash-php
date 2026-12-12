<?php

namespace App\Gnucash\Services;

use Illuminate\Support\Facades\DB;

/**
 * Maps a stored "assoc_uri" slot value (e.g. "20260213%20-%20Tony's.jpg") to a real file.
 *
 * Safety: only values that actually appear in the book are served, and the resolved
 * path must stay inside the configured receipts directory (no "..", no symlink escape).
 */
class ReceiptResolver
{
    public function pathFor(string $stored): ?string
    {
        if ($stored === '' || str_contains($stored, "\0")) {
            return null;
        }

        $referenced = DB::connection('gnucash')->table('slots')
            ->where('name', 'assoc_uri')->where('string_val', $stored)->exists();
        if (! $referenced) {
            return null;
        }

        $base = realpath((string) config('gnucash.receipts_path'));
        if ($base === false) {
            return null;
        }

        $relative = rawurldecode($stored);
        $relative = preg_replace('#^file://#i', '', $relative);
        $path = realpath($base.DIRECTORY_SEPARATOR.ltrim($relative, '/'));

        if ($path === false || ! is_file($path) || ! str_starts_with($path, $base.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $path;
    }

    public function exists(string $stored): bool
    {
        return $this->pathFor($stored) !== null;
    }
}
