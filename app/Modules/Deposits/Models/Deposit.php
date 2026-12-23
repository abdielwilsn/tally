<?php

namespace App\Modules\Deposits\Models;

use App\Modules\Ledger\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A credited external deposit. Shares its primary key with its ledger
 * transaction; (provider, provider_reference) is unique, so the same
 * underlying deposit can never be credited twice. Append-only.
 *
 * @property string $transaction_id
 * @property string $provider
 * @property string $provider_reference
 * @property string $wallet_id
 * @property int $amount
 * @property string $currency
 * @property CarbonImmutable $created_at
 */
#[Table(key: 'transaction_id', keyType: 'string', incrementing: false)]
#[Fillable(['transaction_id', 'provider', 'provider_reference', 'wallet_id', 'amount', 'currency'])]
class Deposit extends Model
{
    public const UPDATED_AT = null;

    /**
     * Get the ledger transaction that credited the wallet.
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
            'amount' => 'integer',
        ];
    }
}
