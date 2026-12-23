<?php

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Enums\TransactionType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The header of one money movement. Append-only: the database rejects
 * updates and deletes.
 *
 * @property string $id
 * @property TransactionType $type
 * @property int $amount
 * @property string $currency
 * @property string|null $correlation_id
 * @property CarbonImmutable $created_at
 */
#[Fillable(['type', 'amount', 'correlation_id'])]
class Transaction extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * Mirrors the column default so a newly posted transaction reports it.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => 'NGN',
    ];

    /**
     * Get the ledger entries that make up the transaction.
     *
     * @return HasMany<LedgerEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => TransactionType::class,
            'amount' => 'integer',
        ];
    }
}
