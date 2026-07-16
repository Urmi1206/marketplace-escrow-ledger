<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\PaymentVoided;
use App\Notifications\PaymentVoidedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendPaymentVoidedNotification implements ShouldQueue
{
    public function handle(PaymentVoided $event): void
    {
        $event->buyer->notify(new PaymentVoidedNotification(
            amount: $event->amount,
            paymentReference: $event->payment->reference ?? (string) $event->payment->id,
            heldBalance: $event->heldBalance->amount,
            availableBalance: $event->availableBalance->amount,
        ));
    }
}
