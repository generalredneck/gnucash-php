<?php

namespace App\Gnucash\Write;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Consistent snapshots of the book, taken with SQLite's VACUUM INTO before any write session. */
class BackupService
{
    public function dir(): string
    {
        return (string) config('gnucash.backup_dir');
    }

    /** @return list<string> newest first */
    public function list(): array
    {
        $files = glob($this->dir().'/*.gnucash') ?: [];
        rsort($files);

        return $files;
    }

    /** Take a backup unless a recent one exists (or $force). Returns the path of the newest backup. */
    public function ensureRecent(bool $force = false): string
    {
        $latest = $this->list()[0] ?? null;
        $interval = max(0, (int) config('gnucash.backup_min_interval_minutes')) * 60;
        if (! $force && $latest !== null && (time() - filemtime($latest)) < $interval) {
            return $latest;
        }

        return $this->create();
    }

    public function create(): string
    {
        $dir = $this->dir();
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Cannot create backup directory {$dir}");
        }

        $base = pathinfo((string) config('database.connections.gnucash_rw.database'), PATHINFO_FILENAME);
        $target = sprintf('%s/%s-%s.gnucash', $dir, $base, gmdate('Ymd-His'));
        for ($i = 1; file_exists($target); $i++) {   // two backups in the same second
            $target = sprintf('%s/%s-%s-%d.gnucash', $dir, $base, gmdate('Ymd-His'), $i);
        }

        DB::connection('gnucash_rw')->statement('VACUUM INTO ?', [$target]);

        if (! is_file($target) || filesize($target) === 0) {
            throw new RuntimeException('Backup failed: no file was produced. Nothing was written to the book.');
        }
        $this->prune();

        return $target;
    }

    private function prune(): void
    {
        foreach (array_slice($this->list(), max(1, (int) config('gnucash.backup_keep'))) as $old) {
            @unlink($old);
        }
    }
}
