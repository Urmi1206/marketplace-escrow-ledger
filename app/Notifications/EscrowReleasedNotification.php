<?php

declare(strict_types=1);

namespace App\Notifications;

use App\ValueObjects\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class EscrowReleasedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Money $sellerAmount,
        public readonly Money $platformFee,
        public readonly string $paymentReference,
        public readonly string $transactionReference,
        public readonly string $role,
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
            'type' => 'escrow_released',
            'role' => $this->role,
            'seller_amount' => $this->sellerAmount->amount,
            'platform_fee' => $this->platformFee->amount,
            'currency' => $this->sellerAmount->currency->value,
            'payment_reference' => $this->paymentReference,
            'transaction_reference' => $this->transactionReference,
            'message' => sprintf(
                'Escrow released: seller receives %s (fee %s).',
                $this->sellerAmount->format(),
                $this->platformFee->format(),
            ),
        ];
    }
}
