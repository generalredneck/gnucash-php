<?php

namespace App\Gnucash\Write;

use Illuminate\Database\Connection;

/** Reads and writes slot rows laid out the way GnuCash lays them out (verified against a GnuCash 5 book). */
final class Slots
{
    public const EPOCH = '1970-01-01 00:00:00';

    /** Upsert a string slot (type 4), or a gdate slot (type 10) when $gdate is given. */
    public static function put(Connection $db, string $objGuid, string $name, ?string $string = null, ?string $gdate = null): void
    {
        $row = [
            'slot_type' => $gdate !== null ? 10 : 4,
            'int64_val' => 0,
            'string_val' => $string,
            'double_val' => null,
            'timespec_val' => self::EPOCH,
            'guid_val' => null,
            'numeric_val_num' => 0,
            'numeric_val_denom' => 1,
            'gdate_val' => $gdate,
        ];
        $updated = $db->table('slots')->where('obj_guid', $objGuid)->where('name', $name)->update($row);
        if ($updated === 0) {
            $db->table('slots')->insert($row + ['obj_guid' => $objGuid, 'name' => $name]);
        }
    }

    public static function remove(Connection $db, string $objGuid, string $name): void
    {
        $db->table('slots')->where('obj_guid', $objGuid)->where('name', $name)->delete();
    }
}
