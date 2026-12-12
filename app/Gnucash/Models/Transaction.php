<?php

namespace App\Gnucash\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Transaction extends GnucashModel
{
    protected $table = 'transactions';

    /**
     * The posting date as Y-m-d. GnuCash stores post_date as "YYYY-MM-DD 10:59:00" (UTC);
     * the calendar date is the date part verbatim. We never convert time zones.
     */
    public function postDate(): string
    {
        return substr((string) $this->getRawOriginal('post_date'), 0, 10);
    }

    public function splits(): HasMany
    {
        return $this->hasMany(Split::class, 'tx_guid', 'guid');
    }

    /** Attached receipt filename (slot "assoc_uri"), if any. */
    public function attachment(): ?string
    {
        return Slot::query()->where('obj_guid', $this->guid)->where('name', 'assoc_uri')->value('string_val');
    }
}
