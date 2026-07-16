<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\LedgerTransaction;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class TransactionReversed implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly User $actor,
        public readonly LedgerTransaction $original,
        public readonly LedgerTransaction $reversal,
    ) {}
}
