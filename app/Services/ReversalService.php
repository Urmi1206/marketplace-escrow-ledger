<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\AuditContext;
use App\DTOs\Ledger\LedgerEntryData;
use App\DTOs\ReverseTransactionDTO;
use App\DTOs\ReverseTransactionResult;
use App\Enums\TransactionStatus;
use App\Events\TransactionReversed;
use App\Exceptions\InvalidTransactionStateException;
use App\Models\AuditLog;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\DB;

final class ReversalService
{
    public function __construct(
        private readonly LedgerService $ledgerService,
        private readonly WalletService $walletService,
    ) {}

    /**
     * Reverse a posted ledger transaction by appending opposite entries.
     * Original entries are never mutated or deleted.
     */
    public function reverse(
        User $actor,
        ReverseTransactionDTO $dto,
        AuditContext $auditContext,
    ): ReverseTransactionResult {
        return DB::transaction(function () use ($actor, $dto, $auditContext): ReverseTransactionResult {
            /** @var LedgerTransaction $original */
            $original = LedgerTransaction::query()
                ->whereKey($dto->transactionId)
                ->lockForUpdate()
                ->firstOrFail();

            $original->load('ledgerEntries');

            if ($original->status !== TransactionStatus::POSTED) {
                throw new InvalidTransactionStateException(
                    sprintf(
                        'Only posted transactions can be reversed. Current status: %s.',
                        $original->status->value,
                    ),
                );
            }

            if ($original->reversals()->exists()) {
                throw new InvalidTransactionStateException(
                    'Transaction has already been reversed.',
                );
            }

            if ($original->ledgerEntries->isEmpty()) {
                throw new InvalidTransactionStateException(
                    'Cannot reverse a transaction with no entries.',
                );
            }

            $this->assertOriginalBalanced($original);

            $originalEntrySnapshot = $original->ledgerEntries
                ->map(static fn (LedgerEntry $entry): array => [
                    'id' => $entry->id,
                    'entry_type' => $entry->entry_type,
                    'amount' => $entry->amount,
                    'currency' => $entry->currency,
                    'ledger_account_id' => $entry->ledger_account_id,
                ])
                ->all();

            $reversal = $this->ledgerService->reverseTransaction(
                transaction: $original,
                createdBy: $actor->id,
                description: sprintf('Reversal of transaction %s', $original->reference),
            );

            $original->refresh();

            $this->recalculateAffectedWallets($original);

            AuditLog::query()->create([
                'user_id' => $actor->id,
                'request_id' => $auditContext->requestId,
                'trace_id' => $auditContext->traceId,
                'actor_id' => $actor->id,
                'action' => 'ledger.reverse',
                'entity' => 'ledger_transaction',
                'entity_id' => $original->id,
                'ip_address' => $auditContext->ipAddress,
                'user_agent' => $auditContext->userAgent,
                'metadata' => [
                    'original_transaction' => $original->reference,
                    'reversal_transaction' => $reversal->reference,
                    'original_entry_ids' => array_column($originalEntrySnapshot, 'id'),
                    'status' => TransactionStatus::REVERSED->value,
                ],
            ]);

            TransactionReversed::dispatch(
                $actor,
                $original->fresh() ?? $original,
                $reversal,
            );

            return new ReverseTransactionResult(
                originalTransaction: $original->reference,
                reversalTransaction: $reversal->reference,
                status: TransactionStatus::REVERSED,
            );
        });
    }

    private function assertOriginalBalanced(LedgerTransaction $transaction): void
    {
        /** @var list<LedgerEntryData> $entries */
        $entries = [];

        foreach ($transaction->ledgerEntries as $entry) {
            $entries[] = new LedgerEntryData(
                ledgerAccountId: $entry->ledger_account_id,
                entryType: $entry->entry_type,
                money: new Money($entry->amount, $entry->currency),
            );
        }

        $this->ledgerService->validateBalanced($entries);
    }

    private function recalculateAffectedWallets(LedgerTransaction $transaction): void
    {
        $accountIds = [];

        foreach ($transaction->ledgerEntries as $entry) {
            $accountIds[$entry->ledger_account_id] = $entry->ledger_account_id;
        }

        if ($accountIds === []) {
            return;
        }

        $accounts = LedgerAccount::query()
            ->whereIn('id', array_values($accountIds))
            ->whereNotNull('wallet_id')
            ->orderBy('wallet_id')
            ->get();

        /** @var array<int, Wallet> $walletsById */
        $walletsById = [];

        foreach ($accounts as $account) {
            $wallet = $account->wallet;

            if ($wallet === null) {
                continue;
            }

            $walletsById[$wallet->id] = $wallet;
        }

        ksort($walletsById, SORT_NUMERIC);

        foreach ($walletsById as $wallet) {
            $this->walletService->recalculateBalance($wallet);
        }
    }
}
