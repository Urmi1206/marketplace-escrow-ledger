<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $reference
 * @property TransactionType $transaction_type
 * @property string|null $description
 * @property TransactionStatus $status
 * @property int|null $created_by
 * @property int|null $reversed_transaction_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, LedgerEntry> $ledgerEntries
 * @property-read User|null $creator
 * @property-read LedgerTransaction|null $reversedTransaction
 * @property-read Collection<int, LedgerTransaction> $reversals
 */
class LedgerTransaction extends Model
{
    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'transaction_type' => TransactionType::class,
            'status' => TransactionStatus::class,
        ];
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Original transaction this row reverses (when type is reversal).
     *
     * @return BelongsTo<LedgerTransaction, $this>
     */
    public function reversedTransaction(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_transaction_id');
    }

    /**
     * Reversal transactions that point at this transaction.
     *
     * @return HasMany<LedgerTransaction, $this>
     */
    public function reversals(): HasMany
    {
        return $this->hasMany(self::class, 'reversed_transaction_id');
    }
}
