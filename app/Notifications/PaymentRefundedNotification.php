<?php

declare(strict_types=1);

namespace App\Notifications;

use App\ValueObjects\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class PaymentRefundedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Money $refundAmount,
        public readonly int $remainingRefundable,
        public readonly string $paymentReference,
        public readonly string $transactionReference,
        public readonly string $paymentStatus,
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
            'type' => 'payment_refunded',
            'role' => $this->role,
            'refund_amount' => $this->refundAmount->amount,
            'remaining_refundable' => $this->remainingRefundable,
            'currency' => $this->refundAmount->currency->value,
            'payment_reference' => $this->paymentReference,
            'transaction_reference' => $this->transactionReference,
            'payment_status' => $this->paymentStatus,
            'message' => sprintf(
                'Refund of %s completed. Remaining refundable: %d. Status: %s.',
                $this->refundAmount->format(),
                $this->remainingRefundable,
                $this->paymentStatus,
            ),
        ];
    }
}
