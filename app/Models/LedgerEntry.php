<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Currency;
use App\Enums\EntryType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $ledger_transaction_id
 * @property int $ledger_account_id
 * @property EntryType $entry_type
 * @property int $amount
 * @property Currency $currency
 * @property Carbon|null $created_at
 * @property-read LedgerTransaction $ledgerTransaction
 * @property-read LedgerAccount $ledgerAccount
 */
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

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
            'entry_type' => EntryType::class,
            'amount' => 'integer',
            'currency' => Currency::class,
        ];
    }

    public function isDebit(): bool
    {
        return $this->entry_type === EntryType::DEBIT;
    }

    public function isCredit(): bool
    {
        return $this->entry_type === EntryType::CREDIT;
    }

    /**
     * @return BelongsTo<LedgerTransaction, $this>
     */
    public function ledgerTransaction(): BelongsTo
    {
        return $this->belongsTo(LedgerTransaction::class);
    }

    /**
     * @return BelongsTo<LedgerAccount, $this>
     */
    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class);
    }
}
