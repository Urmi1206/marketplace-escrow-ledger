<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class EscrowReleased implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly User $actor,
        public readonly User $seller,
        public readonly Wallet $sellerWallet,
        public readonly Payment $payment,
        public readonly LedgerTransaction $transaction,
        public readonly Money $grossAmount,
        public readonly Money $sellerAmount,
        public readonly Money $platformFee,
    ) {}
}
