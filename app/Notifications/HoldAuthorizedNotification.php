<?php

declare(strict_types=1);

namespace App\Notifications;

use App\ValueObjects\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class HoldAuthorizedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Money $amount,
        public readonly string $paymentReference,
        public readonly string $holdReference,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'hold_authorized',
            'amount' => $this->amount->amount,
            'currency' => $this->amount->currency->value,
            'payment_reference' => $this->paymentReference,
            'hold_reference' => $this->holdReference,
            'message' => sprintf(
                'Payment of %s authorized and funds held.',
                $this->amount->format(),
            ),
        ];
    }
}
