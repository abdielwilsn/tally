<?php

namespace App\Modules\Transfers\Models;

use App\Modules\Ledger\Models\Transaction;
use App\Modules\Wallets\Models\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An internal transfer. Shares its primary key with its ledger transaction.
 * Append-only: the database rejects updates and deletes.
 *
 * @property string $transaction_id
 * @property string $source_wallet_id
 * @property string $destination_wallet_id
 * @property string $reference
 * @property string $request_hash
 * @property CarbonImmutable $created_at
 * @property-read Transaction $transaction
 */
#[Table(key: 'transaction_id', keyType: 'string', incrementing: false)]
#[Fillable(['transaction_id', 'source_wallet_id', 'destination_wallet_id', 'reference', 'request_hash'])]
class Transfer extends Model
{
    public const UPDATED_AT = null;

    /**
     * Get the ledger transaction that moved the money.
     *
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * Get the wallet the money left.
     *
     * @return BelongsTo<Wallet, $this>
     */
    public function sourceWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'source_wallet_id');
    }

    /**
     * Get the wallet the money arrived in.
     *
     * @return BelongsTo<Wallet, $this>
     */
    public function destinationWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'destination_wallet_id');
    }
}
