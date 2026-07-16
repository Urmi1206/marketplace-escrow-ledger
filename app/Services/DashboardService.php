<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\DashboardActivityItem;
use App\DTOs\DashboardResult;
use App\Enums\EntryType;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Exceptions\UnauthorizedWalletAccessException;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;

/**
 * Aggregated dashboard metrics for a user's wallet.
 *
 * Designed for a single read path: balances, volume totals, payment counts,
 * and recent activity are each loaded once (no duplicate ledger/hold queries).
 */
final class DashboardService
{
    private const RECENT_ACTIVITY_LIMIT = 10;

    public function __construct(
        private readonly WalletService $walletService,
    ) {}

    public function forUser(User $user): DashboardResult
    {
        $wallet = $this->resolveOwnedWallet($user);
        $account = $this->resolveWalletLedgerAccount($wallet);

        $balances = $this->walletService->getBalances($wallet);
        $volumes = $this->aggregatePostedVolumes($account);
        $paymentCounts = $this->aggregatePaymentCounts($wallet);
        $recentActivity = $this->recentActivity($account, $wallet);

        return new DashboardResult(
            currency: $wallet->currency,
            walletBalance: $balances->ledgerBalance->amount,
            heldBalance: $balances->heldBalance->amount,
            availableBalance: $balances->availableBalance->amount,
            totalDeposits: $volumes[TransactionType::DEPOSIT->value],
            totalWithdrawals: $volumes[TransactionType::WITHDRAW->value],
            totalTransfers: $volumes[TransactionType::TRANSFER->value],
            pendingHolds: $balances->activeHoldCount,
            capturedPayments: $paymentCounts[PaymentStatus::CAPTURED->value],
            releasedPayments: $paymentCounts[PaymentStatus::RELEASED->value],
            recentActivity: $recentActivity,
        );
    }

    private function resolveOwnedWallet(User $user): Wallet
    {
        $wallet = $user->wallet;

        if ($wallet === null) {
            throw new UnauthorizedWalletAccessException('Wallet not found for authenticated user.');
        }

        if ($wallet->user_id !== $user->id) {
            throw new UnauthorizedWalletAccessException('Users may only access their own wallet.');
        }

        return $wallet;
    }

    private function resolveWalletLedgerAccount(Wallet $wallet): LedgerAccount
    {
        $account = $wallet->ledgerAccount;

        if ($account === null) {
            $account = LedgerAccount::query()
                ->where('wallet_id', $wallet->id)
                ->first();
        }

        if ($account === null) {
            throw new RuntimeException(
                sprintf('Wallet [%d] does not have a ledger account.', $wallet->id),
            );
        }

        return $account;
    }

    /**
     * @return array{deposit: int, withdraw: int, transfer: int}
     */
    private function aggregatePostedVolumes(LedgerAccount $account): array
    {
        $types = [
            TransactionType::DEPOSIT->value,
            TransactionType::WITHDRAW->value,
            TransactionType::TRANSFER->value,
        ];

        /** @var list<stdClass> $rows */
        $rows = DB::table('ledger_entries')
            ->join(
                'ledger_transactions',
                'ledger_transactions.id',
                '=',
                'ledger_entries.ledger_transaction_id',
            )
            ->where('ledger_entries.ledger_account_id', $account->id)
            ->where('ledger_transactions.status', TransactionStatus::POSTED->value)
            ->whereIn('ledger_transactions.transaction_type', $types)
            ->groupBy('ledger_transactions.transaction_type')
            ->selectRaw('ledger_transactions.transaction_type as transaction_type, SUM(ledger_entries.amount) as total')
            ->get()
            ->all();

        $volumes = [
            TransactionType::DEPOSIT->value => 0,
            TransactionType::WITHDRAW->value => 0,
            TransactionType::TRANSFER->value => 0,
        ];

        foreach ($rows as $row) {
            $type = $this->toString($row->transaction_type);

            if (array_key_exists($type, $volumes)) {
                $volumes[$type] = $this->toInt($row->total);
            }
        }

        return $volumes;
    }

    /**
     * @return array{captured: int, released: int}
     */
    private function aggregatePaymentCounts(Wallet $wallet): array
    {
        $statuses = [
            PaymentStatus::CAPTURED->value,
            PaymentStatus::RELEASED->value,
        ];

        /** @var list<stdClass> $rows */
        $rows = Payment::query()
            ->where(function ($query) use ($wallet): void {
                $query
                    ->where('buyer_wallet_id', $wallet->id)
                    ->orWhere('seller_wallet_id', $wallet->id);
            })
            ->whereIn('status', $statuses)
            ->toBase()
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) as aggregate')
            ->get()
            ->all();

        $counts = [
            PaymentStatus::CAPTURED->value => 0,
            PaymentStatus::RELEASED->value => 0,
        ];

        foreach ($rows as $row) {
            $status = $this->toString($row->status);

            if (array_key_exists($status, $counts)) {
                $counts[$status] = $this->toInt($row->aggregate);
            }
        }

        return $counts;
    }

    /**
     * @return list<DashboardActivityItem>
     */
    private function recentActivity(LedgerAccount $account, Wallet $wallet): array
    {
        /** @var list<LedgerEntry> $entries */
        $entries = LedgerEntry::query()
            ->where('ledger_account_id', $account->id)
            ->with('ledgerTransaction')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::RECENT_ACTIVITY_LIMIT)
            ->get()
            ->all();

        $items = [];

        foreach ($entries as $entry) {
            $transaction = $entry->ledgerTransaction;
            $signedAmount = $entry->entry_type === EntryType::DEBIT
                ? $entry->amount
                : -$entry->amount;

            $items[] = new DashboardActivityItem(
                reference: $transaction->reference,
                type: $transaction->transaction_type->value,
                status: $transaction->status->value,
                amount: $signedAmount,
                formattedAmount: (new Money($signedAmount, $wallet->currency))->format(),
                createdAt: $entry->created_at ?? Carbon::now(),
            );
        }

        return $items;
    }

    private function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return 0;
    }

    private function toString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }
}
