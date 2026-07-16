<?php

declare(strict_types=1);

namespace App\Notifications;

use App\ValueObjects\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class MoneyTransferredNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Money $amount,
        public readonly string $transactionReference,
        public readonly string $role,
        public readonly ?string $description,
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
            'type' => 'money_transferred',
            'role' => $this->role,
            'amount' => $this->amount->amount,
            'currency' => $this->amount->currency->value,
            'transaction_reference' => $this->transactionReference,
            'description' => $this->description,
            'message' => sprintf(
                'Transfer of %s %s.',
                $this->amount->format(),
                $this->role === 'sender' ? 'sent' : 'received',
            ),
        ];
    }
}
