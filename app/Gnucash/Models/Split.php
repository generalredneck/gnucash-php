<?php

namespace App\Gnucash\Models;

use App\Gnucash\Support\Amount;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Split extends GnucashModel
{
    protected $table = 'splits';

    /** Amount in the transaction's currency. */
    public function value(): Amount
    {
        return new Amount((int) $this->value_num, (int) $this->value_denom);
    }

    /** Amount in the account's commodity (what balances are built from). */
    public function quantity(): Amount
    {
        return new Amount((int) $this->quantity_num, (int) $this->quantity_denom);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_guid', 'guid');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'tx_guid', 'guid');
    }
}
