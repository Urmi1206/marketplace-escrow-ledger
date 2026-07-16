<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Currency;
use App\Enums\WalletStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property Currency $currency
 * @property int $cached_balance
 * @property WalletStatus $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read LedgerAccount|null $ledgerAccount
 * @property-read Collection<int, Hold> $holds
 * @property-read Collection<int, Payment> $buyerPayments
 * @property-read Collection<int, Payment> $sellerPayments
 */
class Wallet extends Model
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
            'currency' => Currency::class,
            'cached_balance' => 'integer',
            'status' => WalletStatus::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasOne<LedgerAccount, $this>
     */
    public function ledgerAccount(): HasOne
    {
        return $this->hasOne(LedgerAccount::class);
    }

    /**
     * @return HasMany<Hold, $this>
     */
    public function holds(): HasMany
    {
        return $this->hasMany(Hold::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function buyerPayments(): HasMany
    {
        return $this->hasMany(Payment::class, 'buyer_wallet_id');
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function sellerPayments(): HasMany
    {
        return $this->hasMany(Payment::class, 'seller_wallet_id');
    }
}
