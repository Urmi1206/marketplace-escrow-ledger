<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class DepositCompleted implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly Wallet $wallet,
        public readonly LedgerTransaction $transaction,
        public readonly Money $amount,
    ) {}
}
