<?php

declare(strict_types=1);

namespace App\Notifications;

use App\ValueObjects\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class PaymentVoidedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Money $amount,
        public readonly string $paymentReference,
        public readonly int $heldBalance,
        public readonly int $availableBalance,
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
            'type' => 'payment_voided',
            'amount' => $this->amount->amount,
            'currency' => $this->amount->currency->value,
            'payment_reference' => $this->paymentReference,
            'held_balance' => $this->heldBalance,
            'available_balance' => $this->availableBalance,
            'message' => sprintf(
                'Authorization of %s was voided. Reserved funds released.',
                $this->amount->format(),
            ),
        ];
    }
}
