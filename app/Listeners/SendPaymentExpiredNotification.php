<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\PaymentExpired;
use App\Notifications\PaymentExpiredNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendPaymentExpiredNotification implements ShouldQueue
{
    public function handle(PaymentExpired $event): void
    {
        $event->buyer->notify(new PaymentExpiredNotification(
            amount: $event->amount,
            paymentReference: $event->payment->reference ?? (string) $event->payment->id,
            heldBalance: $event->heldBalance->amount,
            availableBalance: $event->availableBalance->amount,
        ));
    }
}
