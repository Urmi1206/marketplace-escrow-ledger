<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\MoneyWithdrawn;
use App\Notifications\MoneyWithdrawnNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendMoneyWithdrawnNotification implements ShouldQueue
{
    public function handle(MoneyWithdrawn $event): void
    {
        $event->user->notify(new MoneyWithdrawnNotification(
            amount: $event->amount,
            transactionReference: $event->transaction->reference,
        ));
    }
}
