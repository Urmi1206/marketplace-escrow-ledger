<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Hold;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class PaymentExpired implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly User $buyer,
        public readonly Wallet $buyerWallet,
        public readonly Payment $payment,
        public readonly Hold $hold,
        public readonly Money $amount,
        public readonly Money $heldBalance,
        public readonly Money $availableBalance,
    ) {}
}
