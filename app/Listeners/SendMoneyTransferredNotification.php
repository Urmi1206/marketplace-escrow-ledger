<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\MoneyTransferred;
use App\Notifications\MoneyTransferredNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendMoneyTransferredNotification implements ShouldQueue
{
    public function handle(MoneyTransferred $event): void
    {
        $event->sender->notify(new MoneyTransferredNotification(
            amount: $event->amount,
            transactionReference: $event->transaction->reference,
            role: 'sender',
            description: $event->description,
        ));

        $event->recipient->notify(new MoneyTransferredNotification(
            amount: $event->amount,
            transactionReference: $event->transaction->reference,
            role: 'recipient',
            description: $event->description,
        ));
    }
}
