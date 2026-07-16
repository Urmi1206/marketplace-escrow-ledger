<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\Ledger\LedgerEntryData;
use App\Enums\EntryType;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Exceptions\CurrencyMismatchException;
use App\Exceptions\InvalidLedgerEntryException;
use App\Exceptions\InvalidTransactionStateException;
use App\Exceptions\LedgerMismatchException;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\ValueObjects\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class LedgerService
{
    /**
     * Create a balanced, posted ledger transaction with append-only entries.
     *
     * @param  list<LedgerEntryData>  $entries
     */
    public function createTransaction(
        TransactionType $type,
        array $entries,
        ?string $description = null,
        ?int $createdBy = null,
        ?string $reference = null,
        ?int $reversedTransactionId = null,
    ): LedgerTransaction {
        return DB::transaction(function () use (
            $type,
            $entries,
            $description,
            $createdBy,
            $reference,
            $reversedTransactionId,
        ): LedgerTransaction {
            return $this->createTransactionAtomic(
                $type,
                $entries,
                $description,
                $createdBy,
                $reference,
                $reversedTransactionId,
            );
        });
    }

    /**
     * Persist entry legs for a transaction and mark it posted.
     *
     * @param  list<LedgerEntryData>  $entries
     * @param  array<int, LedgerAccount>|null  $lockedAccounts
     * @return Collection<int, LedgerEntry>
     */
    public function postEntries(
        LedgerTransaction $transaction,
        array $entries,
        ?array $lockedAccounts = null,
    ): Collection {
        if ($transaction->status === TransactionStatus::POSTED) {
            throw new InvalidArgumentException('Cannot post entries to an already posted transaction.');
        }

        if ($transaction->status === TransactionStatus::REVERSED) {
            throw new InvalidArgumentException('Cannot post entries to a reversed transaction.');
        }

        $this->validateBalanced($entries);
        $accounts = $lockedAccounts ?? $this->lockAndValidateAccounts($entries);

        /** @var Collection<int, LedgerEntry> $created */
        $created = new Collection;

        foreach ($entries as $entry) {
            $account = $accounts[$entry->ledgerAccountId];

            $created->push(LedgerEntry::query()->create([
                'ledger_transaction_id' => $transaction->id,
                'ledger_account_id' => $account->id,
                'entry_type' => $entry->entryType,
                'amount' => $entry->money->amount,
                'currency' => $entry->money->currency,
            ]));
        }

        $transaction->forceFill([
            'status' => TransactionStatus::POSTED,
        ])->save();

        return $created;
    }

    /**
     * @param  list<LedgerEntryData>  $entries
     *
     * @throws LedgerMismatchException
     * @throws InvalidLedgerEntryException
     * @throws CurrencyMismatchException
     */
    public function validateBalanced(array $entries): void
    {
        if (count($entries) < 2) {
            throw new InvalidLedgerEntryException('A ledger transaction requires at least two legs.');
        }

        $currency = null;
        $totalDebit = 0;
        $totalCredit = 0;

        foreach ($entries as $entry) {
            if ($entry->money->isNegative()) {
                throw new InvalidLedgerEntryException('Ledger entry amounts must not be negative.');
            }

            if ($entry->money->isZero()) {
                throw new InvalidLedgerEntryException('Ledger entry amounts must not be zero.');
            }

            if ($currency === null) {
                $currency = $entry->money->currency;
            } elseif ($currency !== $entry->money->currency) {
                throw new CurrencyMismatchException(
                    sprintf(
                        'All entries in a transaction must share the same currency. Expected %s, got %s.',
                        $currency->value,
                        $entry->money->currency->value,
                    ),
                );
            }

            if ($entry->entryType === EntryType::DEBIT) {
                $totalDebit += $entry->money->amount;
            } else {
                $totalCredit += $entry->money->amount;
            }
        }

        if ($totalDebit !== $totalCredit) {
            throw new LedgerMismatchException(
                sprintf(
                    'Ledger transaction is unbalanced: debit=%d credit=%d.',
                    $totalDebit,
                    $totalCredit,
                ),
            );
        }
    }

    /**
     * Reverse a posted transaction by appending an opposite balanced transaction.
     * Original entries are never mutated (append-only).
     */
    public function reverseTransaction(
        LedgerTransaction $transaction,
        ?int $createdBy = null,
        ?string $description = null,
    ): LedgerTransaction {
        return DB::transaction(function () use ($transaction, $createdBy, $description): LedgerTransaction {
            /** @var LedgerTransaction $locked */
            $locked = LedgerTransaction::query()
                ->whereKey($transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== TransactionStatus::POSTED) {
                throw new InvalidTransactionStateException(
                    sprintf(
                        'Only posted transactions can be reversed. Current status: %s.',
                        $locked->status->value,
                    ),
                );
            }

            if ($locked->reversals()->exists()) {
                throw new InvalidTransactionStateException(
                    'Transaction has already been reversed.',
                );
            }

            $locked->load('ledgerEntries');

            if ($locked->ledgerEntries->isEmpty()) {
                throw new InvalidTransactionStateException(
                    'Cannot reverse a transaction with no entries.',
                );
            }

            /** @var list<LedgerEntryData> $reversalEntries */
            $reversalEntries = [];

            foreach ($locked->ledgerEntries as $entry) {
                $reversalEntries[] = new LedgerEntryData(
                    ledgerAccountId: $entry->ledger_account_id,
                    entryType: $entry->entry_type === EntryType::DEBIT
                        ? EntryType::CREDIT
                        : EntryType::DEBIT,
                    money: new Money($entry->amount, $entry->currency),
                );
            }

            $reversal = $this->createTransactionAtomic(
                type: TransactionType::REVERSAL,
                entries: $reversalEntries,
                description: $description ?? sprintf('Reversal of transaction %s', $locked->reference),
                createdBy: $createdBy,
                reference: null,
                reversedTransactionId: $locked->id,
            );

            $locked->forceFill([
                'status' => TransactionStatus::REVERSED,
            ])->save();

            return $reversal;
        });
    }

    /**
     * Calculate account balance from append-only ledger entries.
     * Convention: balance = sum(debits) - sum(credits).
     */
    public function getAccountBalance(LedgerAccount|int $account): Money
    {
        $ledgerAccount = $account instanceof LedgerAccount
            ? $account
            : LedgerAccount::query()->findOrFail($account);

        $totalDebit = (int) LedgerEntry::query()
            ->where('ledger_account_id', $ledgerAccount->id)
            ->where('entry_type', EntryType::DEBIT)
            ->sum('amount');

        $totalCredit = (int) LedgerEntry::query()
            ->where('ledger_account_id', $ledgerAccount->id)
            ->where('entry_type', EntryType::CREDIT)
            ->sum('amount');

        return new Money(
            $totalDebit - $totalCredit,
            $ledgerAccount->currency,
        );
    }

    /**
     * @param  list<LedgerEntryData>  $entries
     */
    private function createTransactionAtomic(
        TransactionType $type,
        array $entries,
        ?string $description,
        ?int $createdBy,
        ?string $reference,
        ?int $reversedTransactionId,
    ): LedgerTransaction {
        $this->validateBalanced($entries);
        $accounts = $this->lockAndValidateAccounts($entries);

        $transaction = LedgerTransaction::query()->create([
            'reference' => $reference ?? (string) Str::uuid(),
            'transaction_type' => $type,
            'description' => $description,
            'status' => TransactionStatus::PENDING,
            'created_by' => $createdBy,
            'reversed_transaction_id' => $reversedTransactionId,
        ]);

        $this->postEntries($transaction, $entries, $accounts);

        return $transaction->load('ledgerEntries');
    }

    /**
     * Lock and validate every ledger account referenced by the entry set.
     *
     * Concurrent transfers may reference overlapping accounts in different
     * entry orders (e.g. A→B vs B→A). To prevent InnoDB deadlocks, all
     * multi-row lockForUpdate() calls MUST acquire locks in ascending
     * primary-key order — never in caller/entry order.
     *
     * @param  list<LedgerEntryData>  $entries
     * @return array<int, LedgerAccount>
     */
    private function lockAndValidateAccounts(array $entries): array
    {
        $sortedIds = $this->uniqueAccountIdsSortedAscending($entries);

        /** @var Collection<int, LedgerAccount> $accounts */
        $accounts = $this->lockLedgerAccountsForUpdate($sortedIds);

        $locked = [];

        foreach ($entries as $entry) {
            $account = $accounts->get($entry->ledgerAccountId);

            if ($account === null) {
                throw new InvalidLedgerEntryException(
                    sprintf('Ledger account [%d] was not found.', $entry->ledgerAccountId),
                );
            }

            if ($account->currency !== $entry->money->currency) {
                throw new CurrencyMismatchException(
                    sprintf(
                        'Currency mismatch for account [%d]: account=%s entry=%s.',
                        $account->id,
                        $account->currency->value,
                        $entry->money->currency->value,
                    ),
                );
            }

            $locked[$account->id] = $account;
        }

        return $locked;
    }

    /**
     * Deduplicate account ids and sort them ascending (SORT_NUMERIC).
     *
     * Sorting is applied before lockForUpdate() so lock acquisition order is
     * deterministic regardless of the order legs appear in $entries.
     *
     * @param  list<LedgerEntryData>  $entries
     * @return list<int>
     */
    private function uniqueAccountIdsSortedAscending(array $entries): array
    {
        $accountIds = [];

        foreach ($entries as $entry) {
            $accountIds[$entry->ledgerAccountId] = $entry->ledgerAccountId;
        }

        $sortedIds = array_values($accountIds);
        sort($sortedIds, SORT_NUMERIC);

        return $sortedIds;
    }

    /**
     * Acquire row locks on ledger accounts in ascending primary-key order.
     *
     * IMPORTANT: Always pair lockForUpdate() with orderBy('id') (ASC).
     * Without a deterministic lock order, two concurrent transactions that
     * lock the same accounts in opposite sequences can deadlock.
     *
     * The same rule applies when locking multiple wallets elsewhere:
     * lock rows by ascending primary key only.
     *
     * @param  list<int>  $sortedAccountIds  Must already be sorted ascending.
     * @return Collection<int, LedgerAccount>
     */
    private function lockLedgerAccountsForUpdate(array $sortedAccountIds): Collection
    {
        return LedgerAccount::query()
            ->whereIn('id', $sortedAccountIds)
            // Ascending PK order — required for deadlock-safe concurrent transfers.
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }
}
