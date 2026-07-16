<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\AuditContext;
use App\DTOs\Ledger\LedgerEntryData;
use App\DTOs\RefundPaymentDTO;
use App\DTOs\RefundResult;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Events\PaymentRefunded;
use App\Exceptions\InsufficientFundsException;
use App\Exceptions\InvalidPaymentStateException;
use App\Exceptions\UnauthorizedWalletAccessException;
use App\Models\AuditLog;
use App\Models\LedgerAccount;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RefundService
{
    public function __construct(
        private readonly LedgerService $ledgerService,
        private readonly WalletService $walletService,
    ) {}

    /**
     * Refund captured escrow funds to the buyer (full or partial).
     *
     * Escrow CREDIT / Buyer Wallet DEBIT for the refund amount.
     */
    public function refund(
        User $actor,
        RefundPaymentDTO $dto,
        AuditContext $auditContext,
    ): RefundResult {
        return DB::transaction(function () use ($actor, $dto, $auditContext): RefundResult {
            /** @var Payment $payment */
            $payment = Payment::query()
                ->whereKey($dto->paymentId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->isRefundable($payment->status)) {
                throw new InvalidPaymentStateException(
                    sprintf(
                        'Payment cannot be refunded in status: %s.',
                        $payment->status->value,
                    ),
                );
            }

            [$buyerWallet, $sellerWallet] = $this->lockWalletsInOrder(
                $payment->buyer_wallet_id,
                $payment->seller_wallet_id,
            );

            if ($actor->id !== $buyerWallet->user_id && $actor->id !== $sellerWallet->user_id) {
                throw new UnauthorizedWalletAccessException(
                    'Only the buyer or seller may refund this payment.',
                );
            }

            if ($dto->money->currency !== $payment->currency) {
                throw new InvalidPaymentStateException(
                    sprintf(
                        'Refund currency must match payment currency (%s).',
                        $payment->currency->value,
                    ),
                );
            }

            if (! $dto->money->isPositive()) {
                throw new InvalidPaymentStateException('Refund amount must be positive.');
            }

            $remainingRefundable = $payment->amount - $payment->refunded_amount;

            if ($remainingRefundable <= 0) {
                throw new InvalidPaymentStateException('Payment has no remaining refundable amount.');
            }

            if ($dto->money->amount > $remainingRefundable) {
                throw new InvalidPaymentStateException(
                    sprintf(
                        'Refund amount exceeds remaining refundable amount: available=%d requested=%d.',
                        $remainingRefundable,
                        $dto->money->amount,
                    ),
                );
            }

            $refundAmount = $dto->money;
            $escrowAccount = $this->resolveEscrowAccount($payment->currency);
            $buyerAccount = $this->resolveWalletLedgerAccount($buyerWallet);

            $escrowBalance = $this->ledgerService->getAccountBalance($escrowAccount);

            if ($escrowBalance->isLessThan($refundAmount)) {
                throw new InsufficientFundsException(
                    sprintf(
                        'Insufficient escrow balance: available=%d required=%d.',
                        $escrowBalance->amount,
                        $refundAmount->amount,
                    ),
                );
            }

            $transaction = $this->ledgerService->createTransaction(
                type: TransactionType::REFUND,
                entries: [
                    new LedgerEntryData(
                        ledgerAccountId: $escrowAccount->id,
                        entryType: EntryType::CREDIT,
                        money: $refundAmount,
                    ),
                    new LedgerEntryData(
                        ledgerAccountId: $buyerAccount->id,
                        entryType: EntryType::DEBIT,
                        money: $refundAmount,
                    ),
                ],
                description: sprintf('Refund for payment %s', $payment->reference),
                createdBy: $actor->id,
            );

            $newRefundedAmount = $payment->refunded_amount + $refundAmount->amount;
            $newRemaining = $payment->amount - $newRefundedAmount;
            $newStatus = $newRemaining === 0
                ? PaymentStatus::REFUNDED
                : PaymentStatus::PARTIALLY_REFUNDED;

            $payment->forceFill([
                'refunded_amount' => $newRefundedAmount,
                'refunded_at' => now(),
                'status' => $newStatus,
            ])->save();

            $this->walletService->recalculateBalance($buyerWallet);

            /** @var User $buyer */
            $buyer = User::query()->findOrFail($buyerWallet->user_id);

            AuditLog::query()->create([
                'user_id' => $actor->id,
                'request_id' => $auditContext->requestId,
                'trace_id' => $auditContext->traceId,
                'actor_id' => $actor->id,
                'action' => 'payment.refund',
                'entity' => 'payment',
                'entity_id' => $payment->id,
                'ip_address' => $auditContext->ipAddress,
                'user_agent' => $auditContext->userAgent,
                'metadata' => [
                    'payment_reference' => $payment->reference,
                    'transaction_reference' => $transaction->reference,
                    'refund_amount' => $refundAmount->amount,
                    'refunded_amount' => $newRefundedAmount,
                    'remaining_refundable' => $newRemaining,
                    'currency' => $payment->currency->value,
                    'payment_status' => $newStatus->value,
                ],
            ]);

            PaymentRefunded::dispatch(
                $actor,
                $buyer,
                $buyerWallet->fresh() ?? $buyerWallet,
                $payment->fresh() ?? $payment,
                $transaction,
                $refundAmount,
                $newRemaining,
            );

            return new RefundResult(
                paymentReference: (string) $payment->reference,
                refundAmount: $refundAmount->amount,
                remainingRefundable: $newRemaining,
                paymentStatus: $newStatus,
            );
        });
    }

    private function isRefundable(PaymentStatus $status): bool
    {
        return $status === PaymentStatus::CAPTURED
            || $status === PaymentStatus::PARTIALLY_REFUNDED;
    }

    /**
     * Lock buyer and seller wallets with FOR UPDATE in ascending PK order.
     *
     * @return array{0: Wallet, 1: Wallet}
     */
    private function lockWalletsInOrder(int $buyerWalletId, int $sellerWalletId): array
    {
        $sortedIds = array_values(array_unique([$buyerWalletId, $sellerWalletId]));
        sort($sortedIds, SORT_NUMERIC);

        /** @var Collection<int, Wallet> $locked */
        $locked = Wallet::query()
            ->whereIn('id', $sortedIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $buyerWallet = $locked->get($buyerWalletId);
        $sellerWallet = $locked->get($sellerWalletId);

        if ($buyerWallet === null || $sellerWallet === null) {
            throw new RuntimeException('Buyer or seller wallet could not be locked.');
        }

        return [$buyerWallet, $sellerWallet];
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

    private function resolveEscrowAccount(Currency $currency): LedgerAccount
    {
        /** @var LedgerAccount $account */
        $account = LedgerAccount::query()->firstOrCreate(
            [
                'type' => AccountType::ESCROW,
                'currency' => $currency,
                'is_system' => true,
            ],
            [
                'wallet_id' => null,
                'name' => 'Escrow',
            ],
        );

        return $account;
    }
}
