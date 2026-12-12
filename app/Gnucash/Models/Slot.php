<?php

namespace App\Gnucash\Models;

class Slot extends GnucashModel
{
    protected $table = 'slots';

    protected $primaryKey = 'id';

    protected $keyType = 'int';

    public $incrementing = true;
}
