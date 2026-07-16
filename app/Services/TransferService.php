<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\AuditContext;
use App\DTOs\Ledger\LedgerEntryData;
use App\DTOs\TransferMoneyDTO;
use App\DTOs\TransferResult;
use App\Enums\EntryType;
use App\Enums\TransactionType;
use App\Events\MoneyTransferred;
use App\Exceptions\CurrencyMismatchException;
use App\Exceptions\InsufficientFundsException;
use App\Models\AuditLog;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class TransferService
{
    public function __construct(
        private readonly LedgerService $ledgerService,
        private readonly WalletService $walletService,
    ) {}

    public function transfer(
        User $sender,
        int $recipientUserId,
        TransferMoneyDTO $dto,
        AuditContext $auditContext,
        ?string $description = null,
    ): TransferResult {
        return DB::transaction(function () use (
            $sender,
            $recipientUserId,
            $dto,
            $auditContext,
            $description,
        ): TransferResult {
            if ($sender->id === $recipientUserId) {
                throw new InvalidArgumentException('Cannot transfer to yourself.');
            }

            if (! $dto->money->isPositive()) {
                throw new RuntimeException('Transfer amount must be greater than zero.');
            }

            /** @var User $recipient */
            $recipient = User::query()->findOrFail($recipientUserId);

            $senderWallet = Wallet::query()
                ->where('user_id', $sender->id)
                ->firstOrFail();

            $recipientWallet = Wallet::query()
                ->where('user_id', $recipient->id)
                ->firstOrFail();

            [$senderWallet, $recipientWallet] = $this->lockWalletsAscending(
                $senderWallet,
                $recipientWallet,
            );

            if ($senderWallet->currency !== $recipientWallet->currency) {
                throw new CurrencyMismatchException(
                    sprintf(
                        'Wallet currency mismatch: sender=%s recipient=%s.',
                        $senderWallet->currency->value,
                        $recipientWallet->currency->value,
                    ),
                );
            }

            if ($senderWallet->currency !== $dto->money->currency) {
                throw new CurrencyMismatchException(
                    sprintf(
                        'Currency mismatch: wallet=%s request=%s.',
                        $senderWallet->currency->value,
                        $dto->money->currency->value,
                    ),
                );
            }

            $availableBalance = $this->walletService->getAvailableBalance($senderWallet);

            if ($availableBalance->isLessThan($dto->money)) {
                throw new InsufficientFundsException(
                    sprintf(
                        'Insufficient available balance: available=%d requested=%d.',
                        $availableBalance->amount,
                        $dto->money->amount,
                    ),
                );
            }

            $senderAccount = $this->resolveWalletLedgerAccount($senderWallet);
            $recipientAccount = $this->resolveWalletLedgerAccount($recipientWallet);

            $transaction = $this->ledgerService->createTransaction(
                type: TransactionType::TRANSFER,
                entries: [
                    new LedgerEntryData(
                        ledgerAccountId: $senderAccount->id,
                        entryType: EntryType::CREDIT,
                        money: $dto->money,
                    ),
                    new LedgerEntryData(
                        ledgerAccountId: $recipientAccount->id,
                        entryType: EntryType::DEBIT,
                        money: $dto->money,
                    ),
                ],
                description: $description ?? 'Wallet transfer',
                createdBy: $sender->id,
            );

            $this->walletService->recalculateBalance($senderWallet);
            $this->walletService->recalculateBalance($recipientWallet);

            $senderBalance = $this->walletService->getLedgerBalance($senderWallet);
            $recipientBalance = $this->walletService->getLedgerBalance($recipientWallet);
            $availableBalance = $this->walletService->getAvailableBalance($senderWallet);

            $this->writeAuditLogs(
                sender: $sender,
                recipient: $recipient,
                senderWallet: $senderWallet,
                recipientWallet: $recipientWallet,
                transactionId: $transaction->id,
                transactionReference: $transaction->reference,
                dto: $dto,
                auditContext: $auditContext,
                description: $description,
            );

            MoneyTransferred::dispatch(
                $sender,
                $recipient,
                $senderWallet->fresh() ?? $senderWallet,
                $recipientWallet->fresh() ?? $recipientWallet,
                $transaction,
                $dto->money,
                $description,
            );

            return new TransferResult(
                transactionReference: $transaction->reference,
                senderBalance: $senderBalance,
                recipientBalance: $recipientBalance,
                availableBalance: $availableBalance,
            );
        });
    }

    /**
     * Lock both wallets with FOR UPDATE in ascending primary-key order.
     *
     * Concurrent transfers (A→B and B→A) must acquire locks in the same
     * global order to prevent InnoDB deadlocks.
     *
     * @return array{0: Wallet, 1: Wallet}
     */
    private function lockWalletsAscending(Wallet $senderWallet, Wallet $recipientWallet): array
    {
        $sortedIds = [$senderWallet->id, $recipientWallet->id];
        sort($sortedIds, SORT_NUMERIC);

        /** @var Collection<int, Wallet> $locked */
        $locked = Wallet::query()
            ->whereIn('id', $sortedIds)
            // Ascending PK order — required for deadlock-safe concurrent transfers.
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $lockedSender = $locked->get($senderWallet->id);
        $lockedRecipient = $locked->get($recipientWallet->id);

        if ($lockedSender === null || $lockedRecipient === null) {
            throw new RuntimeException('Failed to lock sender and recipient wallets.');
        }

        return [$lockedSender, $lockedRecipient];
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

    private function writeAuditLogs(
        User $sender,
        User $recipient,
        Wallet $senderWallet,
        Wallet $recipientWallet,
        int $transactionId,
        string $transactionReference,
        TransferMoneyDTO $dto,
        AuditContext $auditContext,
        ?string $description,
    ): void {
        $metadata = [
            'amount' => $dto->money->amount,
            'currency' => $dto->money->currency->value,
            'transaction_reference' => $transactionReference,
            'description' => $description,
            'sender_wallet_id' => $senderWallet->id,
            'recipient_wallet_id' => $recipientWallet->id,
            'sender_user_id' => $sender->id,
            'recipient_user_id' => $recipient->id,
        ];

        AuditLog::query()->create([
            'user_id' => $sender->id,
            'request_id' => $auditContext->requestId,
            'trace_id' => $auditContext->traceId,
            'actor_id' => $sender->id,
            'action' => 'wallet.transfer.sent',
            'entity' => 'ledger_transaction',
            'entity_id' => $transactionId,
            'ip_address' => $auditContext->ipAddress,
            'user_agent' => $auditContext->userAgent,
            'metadata' => $metadata,
        ]);

        AuditLog::query()->create([
            'user_id' => $recipient->id,
            'request_id' => $auditContext->requestId,
            'trace_id' => $auditContext->traceId,
            'actor_id' => $sender->id,
            'action' => 'wallet.transfer.received',
            'entity' => 'ledger_transaction',
            'entity_id' => $transactionId,
            'ip_address' => $auditContext->ipAddress,
            'user_agent' => $auditContext->userAgent,
            'metadata' => $metadata,
        ]);
    }
}
