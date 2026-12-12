<?php

namespace App\Gnucash\Models;

use App\Gnucash\Support\AccountType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends GnucashModel
{
    protected $table = 'accounts';

    protected function casts(): array
    {
        return ['hidden' => 'boolean', 'placeholder' => 'boolean'];
    }

    public function type(): AccountType
    {
        return AccountType::from($this->account_type);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_guid', 'guid');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_guid', 'guid');
    }

    public function splits(): HasMany
    {
        return $this->hasMany(Split::class, 'account_guid', 'guid');
    }

    public function commodity(): BelongsTo
    {
        return $this->belongsTo(Commodity::class, 'commodity_guid', 'guid');
    }
}
