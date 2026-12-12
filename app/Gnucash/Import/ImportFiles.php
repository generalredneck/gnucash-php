<?php

namespace App\Gnucash\Import;

use App\Gnucash\Write\WriteRejected;

/**
 * Uploaded CSV files waiting to be reviewed, kept (with a small JSON note of the file's name) under storage/app/private/import/files/ and forgotten after a day. Tokens are random, 32 hex digits.
 */
final class ImportFiles
{
    public const MAX_AGE = 86400;

    private function dir(): string
    {
        return rtrim((string) config('gnucash.import_dir'), '/').'/files';
    }

    public static function validToken(string $t): bool
    {
        return (bool) preg_match('/^[0-9a-f]{32}$/', $t);
    }

    /** @return string token */
    public function store(string $path, string $originalName): string
    {
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            throw WriteRejected::because('That file is empty.', 'file');
        }
        if ($size > (int) config('gnucash.import_max_kb') * 1024) {
            throw WriteRejected::because('That file is larger than '.config('gnucash.import_max_kb').' KB.', 'file');
        }
        if (! is_dir($this->dir()) && ! @mkdir($this->dir(), 0775, true) && ! is_dir($this->dir())) {
            throw WriteRejected::because('The folder for uploaded files cannot be created.', 'file');
        }
        $this->prune();
        $token = bin2hex(random_bytes(16));
        $meta = json_encode(['name' => mb_substr(basename($originalName), 0, 200), 'at' => time()]);
        if (! @copy($path, $this->dir()."/$token.csv") || @file_put_contents($this->dir()."/$token.json", $meta) === false) {
            $this->forget($token);
            throw WriteRejected::because('The uploaded file could not be saved.', 'file');
        }

        return $token;
    }

    /** @return ?array{bytes: string, name: string} */
    public function load(string $token): ?array
    {
        if (! self::validToken($token) || ! is_file($this->dir()."/$token.csv")) {
            return null;
        }
        $meta = json_decode((string) @file_get_contents($this->dir()."/$token.json"), true);
        $meta = is_array($meta) ? $meta : [];

        return [
            'bytes' => (string) file_get_contents($this->dir()."/$token.csv"),
            'name' => is_string($meta['name'] ?? null) ? $meta['name'] : 'upload.csv',
        ];
    }

    public function forget(string $token): void
    {
        if (self::validToken($token)) {
            @unlink($this->dir()."/$token.csv");
            @unlink($this->dir()."/$token.json");
        }
    }

    public function prune(): void
    {
        foreach (glob($this->dir().'/*.{csv,json}', GLOB_BRACE) ?: [] as $f) {
            if (@filemtime($f) < time() - self::MAX_AGE) {
                @unlink($f);
            }
        }
    }
}
