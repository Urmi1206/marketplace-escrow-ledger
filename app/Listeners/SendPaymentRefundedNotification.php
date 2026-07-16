<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\PaymentRefunded;
use App\Notifications\PaymentRefundedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendPaymentRefundedNotification implements ShouldQueue
{
    public function handle(PaymentRefunded $event): void
    {
        $paymentReference = $event->payment->reference ?? (string) $event->payment->id;
        $paymentStatus = $event->payment->status->value;

        $event->buyer->notify(new PaymentRefundedNotification(
            refundAmount: $event->refundAmount,
            remainingRefundable: $event->remainingRefundable,
            paymentReference: $paymentReference,
            transactionReference: $event->transaction->reference,
            paymentStatus: $paymentStatus,
            role: 'buyer',
        ));

        if (! $event->actor->is($event->buyer)) {
            $event->actor->notify(new PaymentRefundedNotification(
                refundAmount: $event->refundAmount,
                remainingRefundable: $event->remainingRefundable,
                paymentReference: $paymentReference,
                transactionReference: $event->transaction->reference,
                paymentStatus: $paymentStatus,
                role: 'actor',
            ));
        }
    }
}
