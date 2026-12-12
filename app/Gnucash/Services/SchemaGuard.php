<?php

namespace App\Gnucash\Services;

use Illuminate\Support\Facades\DB;

/**
 * Verifies the opened file really is a GnuCash SQL book with the structure we read.
 * Structure-based (not exact table versions) so newer GnuCash releases keep working.
 */
class SchemaGuard
{
    private const CONNECTION = 'gnucash';

    /** @return array{missing: list<string>, versions: array<string,int>} */
    public function inspect(): array
    {
        $db = DB::connection(self::CONNECTION);
        $missing = [];

        foreach (config('gnucash.required_schema') as $table => $columns) {
            // SQLite column names are case-insensitive, and real GnuCash databases declare
            // some in different case (e.g. gnclock."Hostname"), so compare lower-cased.
            $present = array_map(
                fn ($row) => strtolower($row->name),
                $db->select('select name from pragma_table_info(?)', [$table])
            );
            if ($present === []) {
                $missing[] = $table;

                continue;
            }
            foreach (array_diff(array_map('strtolower', $columns), $present) as $col) {
                $missing[] = "{$table}.{$col}";
            }
        }

        $versions = in_array('versions', $missing, true)
            ? []
            : $db->table('versions')->pluck('table_version', 'table_name')->map(fn ($v) => (int) $v)->all();

        return ['missing' => $missing, 'versions' => $versions];
    }

    public function assertCompatible(): array
    {
        $result = $this->inspect();
        if ($result['missing'] !== []) {
            throw new SchemaMismatch(
                'Not a compatible GnuCash SQL book. Missing: '.implode(', ', $result['missing'])
            );
        }

        return $result;
    }
}
