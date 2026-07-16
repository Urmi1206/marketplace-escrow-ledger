<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\PaymentCaptured;
use App\Notifications\PaymentCapturedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendPaymentCapturedNotification implements ShouldQueue
{
    public function handle(PaymentCaptured $event): void
    {
        $event->buyer->notify(new PaymentCapturedNotification(
            amount: $event->amount,
            paymentReference: $event->payment->reference ?? (string) $event->payment->id,
            transactionReference: $event->transaction->reference,
        ));
    }
}
