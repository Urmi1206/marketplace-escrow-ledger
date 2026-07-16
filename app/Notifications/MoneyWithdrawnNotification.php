<?php

declare(strict_types=1);

namespace App\Notifications;

use App\ValueObjects\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class MoneyWithdrawnNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Money $amount,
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
            'type' => 'money_withdrawn',
            'amount' => $this->amount->amount,
            'currency' => $this->amount->currency->value,
            'transaction_reference' => $this->transactionReference,
            'message' => sprintf(
                'Withdrawal of %s completed.',
                $this->amount->format(),
            ),
        ];
    }
}
