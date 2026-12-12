<?php

namespace App\Gnucash\Models;

use Illuminate\Database\Eloquent\Model;

/** Base for tables in the GnuCash SQL schema: 32-char hex GUID keys, no created/updated columns. */
abstract class GnucashModel extends Model
{
    protected $connection = 'gnucash';

    protected $primaryKey = 'guid';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
