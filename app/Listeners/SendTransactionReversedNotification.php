<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\TransactionReversed;
use App\Notifications\TransactionReversedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendTransactionReversedNotification implements ShouldQueue
{
    public function handle(TransactionReversed $event): void
    {
        $event->actor->notify(new TransactionReversedNotification(
            originalTransactionReference: $event->original->reference,
            reversalTransactionReference: $event->reversal->reference,
        ));
    }
}
