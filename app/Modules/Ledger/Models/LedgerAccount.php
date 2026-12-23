<?php

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Enums\LedgerAccountKind;
use App\Modules\Ledger\Enums\SystemAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A double-entry account. balance = credits - debits.
 *
 * The balance is deliberately not mass assignable: it only changes when the
 * ledger posts entries. The Ledger module knows accounts and IDs only; it has
 * no knowledge of wallets or customers.
 *
 * @property string $id
 * @property LedgerAccountKind $kind
 * @property string|null $wallet_id
 * @property string|null $system_code
 * @property string $currency
 * @property int $balance
 */
#[Fillable(['kind', 'wallet_id'])]
class LedgerAccount extends Model
{
    use HasUuids;

    /**
     * Mirrors the column defaults so a newly opened account reports them.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'balance' => 0,
        'currency' => 'NGN',
    ];

    /**
     * Find one of the platform's system accounts.
     */
    public static function findSystemAccount(SystemAccount $systemAccount): self
    {
        return static::query()->where('system_code', $systemAccount->value)->firstOrFail();
    }

    /**
     * Whether the account belongs to a customer wallet (and so may never go negative).
     */
    public function isCustomerWallet(): bool
    {
        return $this->kind === LedgerAccountKind::CustomerWallet;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => LedgerAccountKind::class,
            'balance' => 'integer',
        ];
    }
}
