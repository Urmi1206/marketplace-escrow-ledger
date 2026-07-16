<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\EscrowReleased;
use App\Notifications\EscrowReleasedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendEscrowReleasedNotification implements ShouldQueue
{
    public function handle(EscrowReleased $event): void
    {
        $event->seller->notify(new EscrowReleasedNotification(
            sellerAmount: $event->sellerAmount,
            platformFee: $event->platformFee,
            paymentReference: $event->payment->reference ?? (string) $event->payment->id,
            transactionReference: $event->transaction->reference,
            role: 'seller',
        ));

        if (! $event->actor->is($event->seller)) {
            $event->actor->notify(new EscrowReleasedNotification(
                sellerAmount: $event->sellerAmount,
                platformFee: $event->platformFee,
                paymentReference: $event->payment->reference ?? (string) $event->payment->id,
                transactionReference: $event->transaction->reference,
                role: 'actor',
            ));
        }
    }
}
