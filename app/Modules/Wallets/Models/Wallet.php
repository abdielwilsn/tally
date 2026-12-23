<?php

namespace App\Modules\Wallets\Models;

use App\Modules\Customers\Models\Customer;
use App\Modules\Ledger\Models\LedgerAccount;
use Carbon\CarbonImmutable;
use Database\Factories\WalletFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A customer's wallet. Its balance lives on its ledger account.
 *
 * @property string $id
 * @property string $customer_id
 * @property string $currency
 * @property CarbonImmutable $created_at
 * @property-read LedgerAccount $ledgerAccount
 */
#[Fillable(['customer_id'])]
#[UseFactory(WalletFactory::class)]
class Wallet extends Model
{
    /** @use HasFactory<WalletFactory> */
    use HasFactory, HasUuids;

    /**
     * Mirrors the column default so a newly created wallet reports its currency.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => 'NGN',
    ];

    /**
     * Get the customer who owns the wallet.
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Get the ledger account that holds the wallet's funds.
     *
     * @return HasOne<LedgerAccount, $this>
     */
    public function ledgerAccount(): HasOne
    {
        return $this->hasOne(LedgerAccount::class);
    }
}
