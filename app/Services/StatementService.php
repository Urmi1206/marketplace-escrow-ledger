<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\StatementLineDTO;
use App\DTOs\StatementQueryDTO;
use App\DTOs\StatementResult;
use App\Enums\EntryType;
use App\Exceptions\UnauthorizedWalletAccessException;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Read-only wallet statement generation from append-only ledger entries.
 */
final class StatementService
{
    public function __construct(
        private readonly WalletService $walletService,
    ) {}

    public function generate(User $user, StatementQueryDTO $query): StatementResult
    {
        $wallet = $this->resolveOwnedWallet($user);
        $account = $this->resolveWalletLedgerAccount($wallet);

        $openingBalance = $this->calculateBalanceBefore($account, $query->from);
        $periodNet = $this->calculatePeriodNet($account, $query->from, $query->to);
        $closingBalance = $openingBalance + $periodNet;

        $heldBalance = $this->walletService->getHeldBalance($wallet)->amount;
        $availableBalance = $this->walletService->getAvailableBalance($wallet)->amount;

        $baseQuery = $this->periodEntriesQuery($account, $query->from, $query->to);

        $total = (clone $baseQuery)->count();
        $lastPage = max(1, (int) ceil($total / $query->perPage));
        $page = min(max(1, $query->page), $lastPage);
        $offset = ($page - 1) * $query->perPage;

        $priorNetOnPage = $this->calculatePeriodNetBeforeOffset(
            $account,
            $query->from,
            $query->to,
            $offset,
        );

        /** @var list<LedgerEntry> $entries */
        $entries = (clone $baseQuery)
            ->with('ledgerTransaction')
            ->offset($offset)
            ->limit($query->perPage)
            ->get()
            ->all();

        $running = $openingBalance + $priorNetOnPage;
        $lines = [];

        foreach ($entries as $entry) {
            $signed = $this->signedAmount($entry);
            $running += $signed;

            $transaction = $entry->ledgerTransaction;

            $lines[] = new StatementLineDTO(
                reference: $transaction->reference,
                type: $transaction->transaction_type->value,
                description: $transaction->description,
                amount: $signed,
                runningBalance: $running,
                createdAt: $entry->created_at ?? Carbon::now(),
            );
        }

        $fromIndex = $total === 0 ? null : $offset + 1;
        $toIndex = $total === 0 ? null : min($offset + count($lines), $total);

        return new StatementResult(
            openingBalance: $openingBalance,
            closingBalance: $closingBalance,
            heldBalance: $heldBalance,
            availableBalance: $availableBalance,
            transactions: $lines,
            pagination: [
                'current_page' => $page,
                'per_page' => $query->perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'from' => $fromIndex,
                'to' => $toIndex,
            ],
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
        $account = LedgerAccount::query()
            ->where('wallet_id', $wallet->id)
            ->first();

        if ($account === null) {
            throw new RuntimeException(
                sprintf('Wallet [%d] does not have a ledger account.', $wallet->id),
            );
        }

        return $account;
    }

    private function calculateBalanceBefore(LedgerAccount $account, Carbon $from): int
    {
        $debit = (int) LedgerEntry::query()
            ->where('ledger_account_id', $account->id)
            ->where('created_at', '<', $from)
            ->where('entry_type', EntryType::DEBIT)
            ->sum('amount');

        $credit = (int) LedgerEntry::query()
            ->where('ledger_account_id', $account->id)
            ->where('created_at', '<', $from)
            ->where('entry_type', EntryType::CREDIT)
            ->sum('amount');

        return $debit - $credit;
    }

    private function calculatePeriodNet(LedgerAccount $account, Carbon $from, Carbon $to): int
    {
        $debit = (int) LedgerEntry::query()
            ->where('ledger_account_id', $account->id)
            ->whereBetween('created_at', [$from, $to])
            ->where('entry_type', EntryType::DEBIT)
            ->sum('amount');

        $credit = (int) LedgerEntry::query()
            ->where('ledger_account_id', $account->id)
            ->whereBetween('created_at', [$from, $to])
            ->where('entry_type', EntryType::CREDIT)
            ->sum('amount');

        return $debit - $credit;
    }

    private function calculatePeriodNetBeforeOffset(
        LedgerAccount $account,
        Carbon $from,
        Carbon $to,
        int $offset,
    ): int {
        if ($offset <= 0) {
            return 0;
        }

        /** @var list<LedgerEntry> $priorEntries */
        $priorEntries = $this->periodEntriesQuery($account, $from, $to)
            ->limit($offset)
            ->get(['id', 'entry_type', 'amount'])
            ->all();

        $net = 0;

        foreach ($priorEntries as $entry) {
            $net += $this->signedAmount($entry);
        }

        return $net;
    }

    /**
     * @return Builder<LedgerEntry>
     */
    private function periodEntriesQuery(LedgerAccount $account, Carbon $from, Carbon $to): Builder
    {
        return LedgerEntry::query()
            ->where('ledger_account_id', $account->id)
            ->whereBetween('created_at', [$from, $to])
            ->orderBy('created_at')
            ->orderBy('id');
    }

    private function signedAmount(LedgerEntry $entry): int
    {
        return $entry->entry_type === EntryType::DEBIT
            ? $entry->amount
            : -$entry->amount;
    }
}
