<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class TransactionReversedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $originalTransactionReference,
        public readonly string $reversalTransactionReference,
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
            'type' => 'transaction_reversed',
            'original_transaction' => $this->originalTransactionReference,
            'reversal_transaction' => $this->reversalTransactionReference,
            'status' => 'reversed',
            'message' => sprintf(
                'Transaction %s was reversed by %s.',
                $this->originalTransactionReference,
                $this->reversalTransactionReference,
            ),
        ];
    }
}
