<?php

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Enums\EntryDirection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One side of a transaction on one account. Append-only.
 *
 * @property int $id
 * @property string $transaction_id
 * @property string $ledger_account_id
 * @property EntryDirection $direction
 * @property int $amount
 * @property int $balance_after
 * @property CarbonImmutable $created_at
 */
#[Fillable(['transaction_id', 'ledger_account_id', 'direction', 'amount', 'balance_after'])]
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    /**
     * Get the transaction the entry belongs to.
     *
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => EntryDirection::class,
            'amount' => 'integer',
            'balance_after' => 'integer',
        ];
    }
}
