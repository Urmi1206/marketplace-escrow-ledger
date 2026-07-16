<?php

declare(strict_types=1);

namespace App\Livewire\Payments;

use App\Enums\Currency;
use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Models\User;
use App\ValueObjects\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Layout('layouts.app')]
#[Title('Payment Details')]
final class Show extends Component
{
    public Payment $payment;

    public function mount(Payment $payment): void
    {
        $user = Auth::user();

        if (! $user instanceof User || $user->wallet === null) {
            throw new HttpException(403, 'Wallet required to view payment details.');
        }

        $walletId = $user->wallet->id;

        if ($payment->buyer_wallet_id !== $walletId && $payment->seller_wallet_id !== $walletId) {
            throw new HttpException(403, 'You may only view payments for your own wallet.');
        }

        $this->payment = $payment->load([
            'buyerWallet.user',
            'sellerWallet.user',
            'hold',
        ]);
    }

    public function render(): View
    {
        $timezoneConfig = config('app.timezone');
        $timezone = is_string($timezoneConfig) ? $timezoneConfig : 'UTC';
        $currency = $this->payment->currency;

        /** @var Collection<int, AuditLog> $auditLogs */
        $auditLogs = AuditLog::query()
            ->with('actor')
            ->where('entity', 'payment')
            ->where('entity_id', $this->payment->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $transactionReferences = $this->collectTransactionReferences($auditLogs);

        $ledgerQuery = LedgerTransaction::query()
            ->with('ledgerEntries.ledgerAccount')
            ->orderBy('created_at')
            ->orderBy('id');

        if ($transactionReferences !== []) {
            $paymentReference = (string) ($this->payment->reference ?? '');

            $ledgerQuery->where(function ($query) use ($transactionReferences, $paymentReference): void {
                $query->whereIn('reference', $transactionReferences);

                if ($paymentReference !== '') {
                    $query->orWhere('description', 'like', '%'.$paymentReference.'%');
                }
            });
        } elseif ($this->payment->reference !== null && $this->payment->reference !== '') {
            $ledgerQuery->where('description', 'like', '%'.$this->payment->reference.'%');
        } else {
            $ledgerQuery->whereRaw('1 = 0');
        }

        /** @var Collection<int, LedgerTransaction> $ledgerTransactions */
        $ledgerTransactions = $ledgerQuery->get();

        foreach ($ledgerTransactions as $transaction) {
            if ($transaction->reference !== '' && ! in_array($transaction->reference, $transactionReferences, true)) {
                $transactionReferences[] = $transaction->reference;
            }
        }

        return view('livewire.payments.show', [
            'buyerName' => $this->payment->buyerWallet->user->name,
            'buyerEmail' => $this->payment->buyerWallet->user->email,
            'sellerName' => $this->payment->sellerWallet->user->name,
            'sellerEmail' => $this->payment->sellerWallet->user->email,
            'amount' => $this->formatAmount($this->payment->amount, $currency),
            'fee' => $this->formatAmount($this->payment->fee, $currency),
            'netAmount' => $this->formatAmount($this->payment->net_amount, $currency),
            'refundedAmount' => $this->formatAmount($this->payment->refunded_amount, $currency),
            'status' => $this->payment->status->value,
            'reference' => (string) ($this->payment->reference ?? '—'),
            'transactionReferences' => $transactionReferences,
            'timeline' => $this->buildTimeline($auditLogs, $timezone),
            'hold' => $this->mapHold($timezone, $currency),
            'ledgerTransactions' => $this->mapLedgerTransactions($ledgerTransactions, $timezone),
            'auditLogs' => $this->mapAuditLogs($auditLogs, $timezone),
        ]);
    }

    public function statusBadgeVariant(string $status): string
    {
        return match ($status) {
            PaymentStatus::AUTHORIZED->value => 'warning',
            PaymentStatus::CAPTURED->value => 'primary',
            PaymentStatus::RELEASED->value => 'success',
            PaymentStatus::REFUNDED->value,
            PaymentStatus::PARTIALLY_REFUNDED->value => 'info',
            PaymentStatus::VOIDED->value => 'secondary',
            PaymentStatus::EXPIRED->value => 'dark',
            PaymentStatus::FAILED->value => 'danger',
            PaymentStatus::REVERSED->value => 'secondary',
            default => 'secondary',
        };
    }

    /**
     * @param  Collection<int, AuditLog>  $auditLogs
     * @return list<string>
     */
    private function collectTransactionReferences(Collection $auditLogs): array
    {
        $references = [];

        foreach ($auditLogs as $log) {
            $metadata = $log->metadata ?? [];
            $reference = $metadata['transaction_reference'] ?? null;

            if (is_string($reference) && $reference !== '' && ! in_array($reference, $references, true)) {
                $references[] = $reference;
            }
        }

        return $references;
    }

    /**
     * @param  Collection<int, AuditLog>  $auditLogs
     * @return list<array{
     *     key: string,
     *     label: string,
     *     description: string,
     *     at: string|null,
     *     state: 'completed'|'current'|'pending'|'skipped'
     * }>
     */
    private function buildTimeline(Collection $auditLogs, string $timezone): array
    {
        $auditByAction = [];

        foreach ($auditLogs as $log) {
            $auditByAction[$log->action] = $log;
        }

        $status = $this->payment->status;

        $authorizedAt = $this->payment->created_at?->timezone($timezone)->format('Y-m-d H:i')
            ?? (isset($auditByAction['payment.authorize'])
                ? $auditByAction['payment.authorize']->created_at?->timezone($timezone)->format('Y-m-d H:i')
                : null);

        $capturedAt = $this->payment->captured_at?->timezone($timezone)->format('Y-m-d H:i')
            ?? (isset($auditByAction['payment.capture'])
                ? $auditByAction['payment.capture']->created_at?->timezone($timezone)->format('Y-m-d H:i')
                : null);

        $releasedAt = $this->payment->released_at?->timezone($timezone)->format('Y-m-d H:i')
            ?? (isset($auditByAction['payment.release'])
                ? $auditByAction['payment.release']->created_at?->timezone($timezone)->format('Y-m-d H:i')
                : null);

        $refundedAt = $this->payment->refunded_at?->timezone($timezone)->format('Y-m-d H:i')
            ?? (isset($auditByAction['payment.refund'])
                ? $auditByAction['payment.refund']->created_at?->timezone($timezone)->format('Y-m-d H:i')
                : null);

        $reversedAt = $this->payment->reversed_at?->timezone($timezone)->format('Y-m-d H:i')
            ?? (isset($auditByAction['payment.reverse'])
                ? $auditByAction['payment.reverse']->created_at?->timezone($timezone)->format('Y-m-d H:i')
                : null);

        $authorizedDone = true;
        $capturedDone = $this->payment->captured_at !== null
            || isset($auditByAction['payment.capture'])
            || in_array($status, [
                PaymentStatus::CAPTURED,
                PaymentStatus::RELEASED,
                PaymentStatus::REFUNDED,
                PaymentStatus::PARTIALLY_REFUNDED,
                PaymentStatus::REVERSED,
            ], true);
        $releasedDone = $this->payment->released_at !== null
            || isset($auditByAction['payment.release'])
            || $status === PaymentStatus::RELEASED;
        $refundedDone = $this->payment->refunded_at !== null
            || isset($auditByAction['payment.refund'])
            || in_array($status, [
                PaymentStatus::REFUNDED,
                PaymentStatus::PARTIALLY_REFUNDED,
            ], true);
        $reversedDone = $this->payment->reversed_at !== null
            || isset($auditByAction['payment.reverse'])
            || $status === PaymentStatus::REVERSED;

        $terminalEarly = in_array($status, [
            PaymentStatus::VOIDED,
            PaymentStatus::EXPIRED,
            PaymentStatus::FAILED,
        ], true)
            || isset($auditByAction['payment.void'])
            || isset($auditByAction['payment.expire']);

        $steps = [
            [
                'key' => 'authorized',
                'label' => 'AUTHORIZED',
                'description' => 'Payment authorized; funds held on buyer wallet.',
                'at' => $authorizedAt,
                'done' => $authorizedDone,
            ],
            [
                'key' => 'captured',
                'label' => 'CAPTURED',
                'description' => 'Funds moved into escrow.',
                'at' => $capturedAt,
                'done' => $capturedDone,
            ],
            [
                'key' => 'released',
                'label' => 'RELEASED',
                'description' => 'Escrow released to seller.',
                'at' => $releasedAt,
                'done' => $releasedDone,
            ],
            [
                'key' => 'refunded',
                'label' => 'REFUNDED',
                'description' => 'Funds refunded to buyer.',
                'at' => $refundedAt,
                'done' => $refundedDone,
            ],
            [
                'key' => 'reversed',
                'label' => 'REVERSED',
                'description' => 'Payment or related ledger activity reversed.',
                'at' => $reversedAt,
                'done' => $reversedDone,
            ],
        ];

        $timeline = [];

        foreach ($steps as $step) {
            if ($step['done']) {
                $state = 'completed';
            } elseif ($this->shouldSkipStep($step['key'], $releasedDone, $refundedDone, $terminalEarly, $capturedDone)) {
                $state = 'skipped';
            } else {
                $state = 'pending';
            }

            $timeline[] = [
                'key' => $step['key'],
                'label' => $step['label'],
                'description' => $step['description'],
                'at' => $step['at'],
                'state' => $state,
            ];
        }

        $currentAssigned = false;

        foreach ($timeline as $index => $item) {
            if ($item['state'] === 'pending' && ! $currentAssigned) {
                $timeline[$index]['state'] = 'current';
                $currentAssigned = true;
            }
        }

        if (isset($auditByAction['payment.void']) || $this->payment->voided_at !== null || $status === PaymentStatus::VOIDED) {
            $timeline[] = [
                'key' => 'voided',
                'label' => 'VOIDED',
                'description' => 'Authorization voided; hold released.',
                'at' => $this->payment->voided_at?->timezone($timezone)->format('Y-m-d H:i')
                    ?? (isset($auditByAction['payment.void'])
                        ? $auditByAction['payment.void']->created_at?->timezone($timezone)->format('Y-m-d H:i')
                        : null),
                'state' => 'completed',
            ];
        }

        if (isset($auditByAction['payment.expire']) || $status === PaymentStatus::EXPIRED) {
            $expireAt = null;

            if (isset($auditByAction['payment.expire'])) {
                $expireAt = $auditByAction['payment.expire']->created_at?->timezone($timezone)->format('Y-m-d H:i');
            }

            $timeline[] = [
                'key' => 'expired',
                'label' => 'EXPIRED',
                'description' => 'Hold expired automatically.',
                'at' => $expireAt ?? $this->payment->expires_at?->timezone($timezone)->format('Y-m-d H:i'),
                'state' => 'completed',
            ];
        }

        return $timeline;
    }

    private function shouldSkipStep(
        string $key,
        bool $releasedDone,
        bool $refundedDone,
        bool $terminalEarly,
        bool $capturedDone,
    ): bool {
        if ($terminalEarly && in_array($key, ['captured', 'released', 'refunded', 'reversed'], true)) {
            return true;
        }

        if ($key === 'released' && $refundedDone && ! $releasedDone) {
            return true;
        }

        if ($key === 'refunded' && $releasedDone && ! $refundedDone) {
            return true;
        }

        if ($key === 'reversed' && ! $capturedDone && ($releasedDone || $refundedDone || $terminalEarly)) {
            return true;
        }

        return false;
    }

    /**
     * @return array{
     *     id: int,
     *     status: string,
     *     amount: string,
     *     expires_at: string|null,
     *     captured_at: string|null,
     *     voided_at: string|null,
     *     created_at: string
     * }|null
     */
    private function mapHold(string $timezone, Currency $currency): ?array
    {
        $hold = $this->payment->hold;

        if ($hold === null) {
            return null;
        }

        return [
            'id' => $hold->id,
            'status' => $hold->status->value,
            'amount' => $this->formatAmount($hold->amount, $currency),
            'expires_at' => $hold->expires_at?->timezone($timezone)->format('Y-m-d H:i'),
            'captured_at' => $hold->captured_at?->timezone($timezone)->format('Y-m-d H:i'),
            'voided_at' => $hold->voided_at?->timezone($timezone)->format('Y-m-d H:i'),
            'created_at' => ($hold->created_at ?? now())->timezone($timezone)->format('Y-m-d H:i'),
        ];
    }

    /**
     * @param  Collection<int, LedgerTransaction>  $transactions
     * @return list<array{
     *     reference: string,
     *     type: string,
     *     status: string,
     *     description: string|null,
     *     created_at: string,
     *     entries: list<array{account: string, entry_type: string, amount: string}>
     * }>
     */
    private function mapLedgerTransactions(Collection $transactions, string $timezone): array
    {
        $rows = [];

        foreach ($transactions as $transaction) {
            $entries = [];

            foreach ($transaction->ledgerEntries as $entry) {
                $entries[] = [
                    'account' => $entry->ledgerAccount->name,
                    'entry_type' => $entry->entry_type->value,
                    'amount' => $this->formatAmount($entry->amount, $entry->currency),
                ];
            }

            $rows[] = [
                'reference' => $transaction->reference,
                'type' => $transaction->transaction_type->value,
                'status' => $transaction->status->value,
                'description' => $transaction->description,
                'created_at' => ($transaction->created_at ?? now())->timezone($timezone)->format('Y-m-d H:i'),
                'entries' => $entries,
            ];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, AuditLog>  $logs
     * @return list<array{
     *     action: string,
     *     actor: string,
     *     request_id: string,
     *     created_at: string,
     *     metadata: string
     * }>
     */
    private function mapAuditLogs(Collection $logs, string $timezone): array
    {
        $rows = [];

        foreach ($logs as $log) {
            $actorModel = $log->actor;
            $actor = $actorModel !== null ? $actorModel->name : 'System';
            $metadata = $log->metadata ?? [];
            $encoded = json_encode($metadata, JSON_UNESCAPED_SLASHES);

            $rows[] = [
                'action' => $log->action,
                'actor' => $actor,
                'request_id' => $log->request_id,
                'created_at' => ($log->created_at ?? now())->timezone($timezone)->format('Y-m-d H:i'),
                'metadata' => is_string($encoded) ? $encoded : '{}',
            ];
        }

        return $rows;
    }

    private function formatAmount(int $amount, Currency $currency): string
    {
        return (new Money($amount, $currency))->format();
    }
}
