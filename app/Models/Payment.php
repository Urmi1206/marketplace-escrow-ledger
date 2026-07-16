<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Currency;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string|null $reference
 * @property int $amount
 * @property int $fee
 * @property int $net_amount
 * @property int $refunded_amount
 * @property Currency $currency
 * @property PaymentStatus $status
 * @property int $buyer_wallet_id
 * @property int $seller_wallet_id
 * @property int|null $hold_id
 * @property Carbon|null $captured_at
 * @property Carbon|null $released_at
 * @property Carbon|null $refunded_at
 * @property Carbon|null $voided_at
 * @property Carbon|null $failed_at
 * @property Carbon|null $reversed_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Wallet $buyerWallet
 * @property-read Wallet $sellerWallet
 * @property-read Hold|null $hold
 */
class Payment extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference',
        'amount',
        'fee',
        'net_amount',
        'refunded_amount',
        'currency',
        'status',
        'buyer_wallet_id',
        'seller_wallet_id',
        'hold_id',
        'captured_at',
        'released_at',
        'refunded_at',
        'voided_at',
        'failed_at',
        'reversed_at',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'fee' => 'integer',
            'net_amount' => 'integer',
            'refunded_amount' => 'integer',
            'currency' => Currency::class,
            'status' => PaymentStatus::class,
            'hold_id' => 'integer',
            'captured_at' => 'datetime',
            'released_at' => 'datetime',
            'refunded_at' => 'datetime',
            'voided_at' => 'datetime',
            'failed_at' => 'datetime',
            'reversed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Wallet, $this>
     */
    public function buyerWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'buyer_wallet_id');
    }

    /**
     * @return BelongsTo<Wallet, $this>
     */
    public function sellerWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'seller_wallet_id');
    }

    /**
     * @return BelongsTo<Hold, $this>
     */
    public function hold(): BelongsTo
    {
        return $this->belongsTo(Hold::class);
    }
}
