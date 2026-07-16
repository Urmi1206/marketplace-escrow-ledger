<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\HoldAuthorized;
use App\Notifications\HoldAuthorizedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendHoldAuthorizedNotification implements ShouldQueue
{
    public function handle(HoldAuthorized $event): void
    {
        $event->buyer->notify(new HoldAuthorizedNotification(
            amount: $event->amount,
            paymentReference: $event->payment->reference ?? (string) $event->payment->id,
            holdReference: (string) $event->hold->id,
        ));
    }
}
