<?php

declare(strict_types=1);

namespace App\Notifications;

use App\ValueObjects\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class PaymentCapturedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Money $amount,
        public readonly string $paymentReference,
        public readonly string $transactionReference,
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
            'type' => 'payment_captured',
            'amount' => $this->amount->amount,
            'currency' => $this->amount->currency->value,
            'payment_reference' => $this->paymentReference,
            'transaction_reference' => $this->transactionReference,
            'message' => sprintf(
                'Payment of %s captured into escrow.',
                $this->amount->format(),
            ),
        ];
    }
}
