<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\AuditContext;
use App\DTOs\Ledger\LedgerEntryData;
use App\DTOs\ReleaseEscrowDTO;
use App\DTOs\ReleaseEscrowResult;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Events\EscrowReleased;
use App\Exceptions\InsufficientFundsException;
use App\Exceptions\InvalidPaymentStateException;
use App\Exceptions\UnauthorizedWalletAccessException;
use App\Models\AuditLog;
use App\Models\LedgerAccount;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ReleaseEscrowService
{
    public function __construct(
        private readonly LedgerService $ledgerService,
        private readonly WalletService $walletService,
    ) {}

    /**
     * Release captured escrow to the seller, deducting the configured platform fee.
     *
     * Escrow CREDIT (full) / Seller DEBIT (net) / Platform Fee DEBIT (fee).
     */
    public function release(
        User $actor,
        ReleaseEscrowDTO $dto,
        AuditContext $auditContext,
    ): ReleaseEscrowResult {
        return DB::transaction(function () use ($actor, $dto, $auditContext): ReleaseEscrowResult {
            /** @var Payment $payment */
            $payment = Payment::query()
                ->whereKey($dto->paymentId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($payment->status !== PaymentStatus::CAPTURED) {
                throw new InvalidPaymentStateException(
                    sprintf(
                        'Only CAPTURED payments can be released. Current status: %s.',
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
                    'Only the buyer or seller may release this payment.',
                );
            }

            $gross = new Money($payment->amount, $payment->currency);
            $feeAmount = $this->calculatePlatformFee($payment->amount);
            $sellerAmountValue = $payment->amount - $feeAmount;

            $fee = new Money($feeAmount, $payment->currency);
            $sellerAmount = new Money($sellerAmountValue, $payment->currency);

            $escrowAccount = $this->resolveEscrowAccount($payment->currency);
            $platformFeeAccount = $this->resolvePlatformFeeAccount($payment->currency);
            $sellerAccount = $this->resolveWalletLedgerAccount($sellerWallet);

            $escrowBalance = $this->ledgerService->getAccountBalance($escrowAccount);

            if ($escrowBalance->isLessThan($gross)) {
                throw new InsufficientFundsException(
                    sprintf(
                        'Insufficient escrow balance: available=%d required=%d.',
                        $escrowBalance->amount,
                        $gross->amount,
                    ),
                );
            }

            /** @var list<LedgerEntryData> $entries */
            $entries = [
                new LedgerEntryData(
                    ledgerAccountId: $escrowAccount->id,
                    entryType: EntryType::CREDIT,
                    money: $gross,
                ),
            ];

            if ($sellerAmountValue > 0) {
                $entries[] = new LedgerEntryData(
                    ledgerAccountId: $sellerAccount->id,
                    entryType: EntryType::DEBIT,
                    money: $sellerAmount,
                );
            }

            if ($feeAmount > 0) {
                $entries[] = new LedgerEntryData(
                    ledgerAccountId: $platformFeeAccount->id,
                    entryType: EntryType::DEBIT,
                    money: $fee,
                );
            }

            if (count($entries) < 2) {
                throw new RuntimeException('Unable to build a balanced release transaction.');
            }

            $transaction = $this->ledgerService->createTransaction(
                type: TransactionType::RELEASE,
                entries: $entries,
                description: sprintf('Release escrow for payment %s', $payment->reference),
                createdBy: $actor->id,
            );

            $payment->forceFill([
                'status' => PaymentStatus::RELEASED,
                'released_at' => now(),
                'fee' => $feeAmount,
                'net_amount' => $sellerAmountValue,
            ])->save();

            $this->walletService->recalculateBalance($sellerWallet);

            /** @var User $seller */
            $seller = User::query()->findOrFail($sellerWallet->user_id);

            AuditLog::query()->create([
                'user_id' => $actor->id,
                'request_id' => $auditContext->requestId,
                'trace_id' => $auditContext->traceId,
                'actor_id' => $actor->id,
                'action' => 'payment.release',
                'entity' => 'payment',
                'entity_id' => $payment->id,
                'ip_address' => $auditContext->ipAddress,
                'user_agent' => $auditContext->userAgent,
                'metadata' => [
                    'payment_reference' => $payment->reference,
                    'transaction_reference' => $transaction->reference,
                    'gross_amount' => $gross->amount,
                    'seller_amount' => $sellerAmountValue,
                    'platform_fee' => $feeAmount,
                    'currency' => $payment->currency->value,
                    'seller_wallet_id' => $sellerWallet->id,
                ],
            ]);

            EscrowReleased::dispatch(
                $actor,
                $seller,
                $sellerWallet->fresh() ?? $sellerWallet,
                $payment->fresh() ?? $payment,
                $transaction,
                $gross,
                $sellerAmount,
                $fee,
            );

            return new ReleaseEscrowResult(
                paymentReference: (string) $payment->reference,
                sellerAmount: $sellerAmountValue,
                platformFee: $feeAmount,
                transactionReference: $transaction->reference,
                paymentStatus: PaymentStatus::RELEASED,
            );
        });
    }

    private function calculatePlatformFee(int $amount): int
    {
        $percent = config('payments.platform_fee_percent', 5);

        if (! is_numeric($percent)) {
            $percent = 5;
        }

        $fee = (int) round($amount * ((float) $percent) / 100);

        if ($fee < 0) {
            return 0;
        }

        if ($fee > $amount) {
            return $amount;
        }

        return $fee;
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

    private function resolvePlatformFeeAccount(Currency $currency): LedgerAccount
    {
        /** @var LedgerAccount $account */
        $account = LedgerAccount::query()->firstOrCreate(
            [
                'type' => AccountType::PLATFORM_FEE,
                'currency' => $currency,
                'is_system' => true,
            ],
            [
                'wallet_id' => null,
                'name' => 'Platform Fee',
            ],
        );

        return $account;
    }
}
