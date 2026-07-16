<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\DepositCompleted;
use App\Notifications\DepositCompletedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendDepositCompletedNotification implements ShouldQueue
{
    public function handle(DepositCompleted $event): void
    {
        $event->user->notify(new DepositCompletedNotification(
            amount: $event->amount,
            transactionReference: $event->transaction->reference,
        ));
    }
}
